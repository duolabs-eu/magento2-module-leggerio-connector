<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Verify\SiteVerifier;
use DuoLabs\LeggerioConnector\Plugin\App\VerifyRoutePlugin;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\ClientFactory;
use Psr\Log\LoggerInterface;

/**
 * Local route of the module's own requests to this shop (0.9.0): past a CDN or firewall in front of the shop.
 *
 * Why: the warm-up, the sitemap import and the Varnish priming request the shop's public URL from the shop's own
 * server. A CDN in front of the shop (Cloudflare, site 11 on 19.12.2026) may refuse the server's own address (403),
 * and every page ends "failed" with no copy. The local route sends the same request (same URL, so the same Host,
 * SNI, scheme and path: the same Varnish cache key, store and HTTPS, no redirect) to the local web server instead,
 * with CURLOPT_CONNECT_TO: by default 127.0.0.1 on the URL's port, or the configured "Local Web Server Address"
 * (Docker, Kubernetes). Not "http://127.0.0.1" with Host and X-Forwarded-Proto: port 80 redirects to HTTPS on most
 * hosts, and the offload header is trusted (and part of the Varnish key) differently everywhere.
 *
 * Proof that the local web server is this shop: a probe of GET /greenlight/verify (VerifyRoutePlugin, answered before
 * routing and never cached) with a fresh challenge, whose signature only this Magento can make (HMAC with the API key,
 * see SiteVerifier). Paths tried: "/greenlight/verify" and, for a URL under a path ("/de/..."), that first segment
 * ("/de/greenlight/verify"). One probe per host and hour; a host whose probe failed uses the public URL and is probed
 * again an hour later. A request over a proven route that fails (no answer, 5xx, 401/403/407/429: a firewall of the
 * local server) is repeated on the public URL by the caller and the host goes public until its next probe.
 *
 * TLS: the certificate is checked as usual (SNI is the shop's host). A shop behind Cloudflare may serve a Cloudflare
 * Origin CA certificate that no public root signs: then, and only for a loopback address or the configured address
 * (the connection does not leave this machine or the network the admin named), the route does not verify the peer.
 * The decision is kept with the route and logged once.
 *
 * State: flag greenlight_origin_route, {hosts: {host: {ok, insecure, address, at, reason}}}; a changed address
 * setting probes again at once.
 */
class OriginRoute
{
    public const FLAG_CODE = 'greenlight_origin_route';
    /** Seconds between probes of a working route. */
    public const PROBE_EVERY = 3600;
    /** Seconds before a failed route is probed again (0.9.1: 10 minutes instead of an hour). */
    public const RETRY_FAILED = 600;
    /**
     * Cache entry kept while a failed probe stands (0.9.1): "cache:flush" removes it, and the next request probes the
     * local web server again at once (after a deployment the shop usually flushes the cache).
     */
    public const FAILED_MARKER = 'greenlight_origin_route_failed';
    public const PROBE_TIMEOUT = 5;
    public const DEFAULT_ADDRESS = '127.0.0.1';

    /** @var array<string, array{ok: bool, insecure: bool, address: string, at: int, reason: string|null}>|null */
    private ?array $hosts = null;
    /** @var array<string, true> Hosts probed again in this process because the cache was flushed */
    private array $reprobed = [];

    /**
     * @param ClientFactory $clientFactory
     * @param Config $config
     * @param FlagManager $flagManager
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Config $config,
        private readonly FlagManager $flagManager,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly ?MaintenanceMode $maintenanceMode = null,
        private readonly ?CacheInterface $cache = null
    ) {
    }

    /**
     * cURL options that send a request for $url over the local route, or null for the public URL.
     *
     * Probes the URL's host first when it has no recent probe.
     *
     * @param string $url
     * @return array<int, mixed>|null
     */
    public function options(string $url): ?array
    {
        try {
            if (!$this->config->isWarmupLocalRoute()) {
                return null;
            }
            $target = self::target($url);
            if ($target === null) {
                return null;
            }
            [$host, $port] = $target;
            $address = $this->address($port);
            $state = $this->hosts()[$host] ?? null;
            $now = $this->clock->now();
            $due = $state === null || $state['address'] !== $address
                || $now - $state['at'] >= ($state['ok'] ? self::PROBE_EVERY : self::RETRY_FAILED);
            if (!$due && !$state['ok'] && !isset($this->reprobed[$host]) && $this->cacheFlushed()) {
                // A cache that keeps nothing (black hole, down) must not mean a probe for every request.
                $this->reprobed[$host] = true;
                $due = true;
            }
            if ($due) {
                // 0.9.1 (site 11, 20.12): no probe while the shop is in maintenance mode, which answers 503; the
                // route is decided after maintenance:disable, on the next request.
                if ($this->isMaintenance()) {
                    return null;
                }
                $state = $this->probe($url, $host, $port, $address);
            }

            return $state['ok'] ? self::curlOptions($host, $port, $address, $state['insecure']) : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: local route not used: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Probe the host of $url again now when its route is failed (0.9.1): a command run by hand (greenlight:submit)
     * must not wait up to 10 minutes for a route that may work again (site 11: the route stayed public after a probe
     * met maintenance mode, and greenlight:submit got Cloudflare's 403). Not in maintenance mode; never throws.
     *
     * @param string $url
     * @return void
     */
    public function recheck(string $url): void
    {
        try {
            $target = self::target($url);
            if ($target === null || !$this->config->isWarmupLocalRoute() || $this->isMaintenance()) {
                return;
            }
            [$host, $port] = $target;
            $state = $this->hosts()[$host] ?? null;
            if ($state !== null && $state['ok']) {
                return;
            }
            $this->probe($url, $host, $port, $this->address($port));
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: local route not checked: ' . $e->getMessage());
        }
    }

    /**
     * A request over the local route failed: the host uses the public URL until its next probe.
     *
     * @param string $url
     * @param string $reason Short reason for the log, e.g. "HTTP 403"
     * @return void
     */
    public function markFailed(string $url, string $reason): void
    {
        $target = self::target($url);
        if ($target === null) {
            return;
        }
        $host = $target[0];
        $state = $this->hosts()[$host] ?? null;
        if ($state === null || !$state['ok']) {
            return;
        }
        $this->save($host, ['ok' => false, 'reason' => $reason, 'at' => $this->clock->now()] + $state);
        $this->markFailedInCache();
        $this->logger->warning(sprintf(
            'Leggerio: the local web server stopped answering as this shop for %s (%s); the public address is used'
            . ' until the next check in %d min.',
            $host,
            $reason,
            intdiv(self::RETRY_FAILED, 60)
        ));
    }

    /**
     * Route of the known hosts, for greenlight:status and the progress report.
     *
     * @return array{route: string, hosts: array<string, array{ok: bool, insecure: bool, reason: string|null,
     *     nextProbeAt: int}>}
     *         route: "off" (setting), "local" (every probed host local), "public" (none), "mixed", "unknown"
     */
    public function summary(): array
    {
        if (!$this->config->isWarmupLocalRoute()) {
            return ['route' => 'off', 'hosts' => []];
        }
        $hosts = [];
        foreach ($this->hosts() as $host => $state) {
            $hosts[$host] = [
                'ok' => $state['ok'],
                'insecure' => $state['insecure'],
                'reason' => $state['reason'],
                'nextProbeAt' => $state['at'] + ($state['ok'] ? self::PROBE_EVERY : self::RETRY_FAILED),
            ];
        }
        $ok = count(array_filter($hosts, static fn (array $h): bool => $h['ok']));
        $route = match (true) {
            $hosts === [] => 'unknown',
            $ok === count($hosts) => 'local',
            $ok === 0 => 'public',
            default => 'mixed',
        };

        return ['route' => $route, 'hosts' => $hosts];
    }

    /**
     * Probe the local web server for $host and keep the result.
     *
     * @param string $url
     * @param string $host
     * @param int $port
     * @param string $address
     * @return array{ok: bool, insecure: bool, address: string, at: int, reason: string|null}
     */
    private function probe(string $url, string $host, int $port, string $address): array
    {
        $previous = $this->hosts()[$host] ?? null;
        $key = $this->config->getApiKey();
        $serviceHost = $this->config->getServiceHost();
        $result = ['ok' => false, 'insecure' => false, 'reason' => 'the module is not connected to the service'];
        if ($key !== '' && $serviceHost !== '') {
            $result = $this->probePaths($url, $host, $port, $address, $key, $serviceHost);
        }
        $state = $result + ['address' => $address, 'at' => $this->clock->now()];
        // Maintenance mode switched on during the probe: its 503 says nothing about the route; keep nothing.
        if (!$state['ok'] && $state['reason'] === 'HTTP 503' && $this->isMaintenance()) {
            return ['reason' => 'maintenance mode'] + $state;
        }
        $this->save($host, $state);
        if (!$state['ok']) {
            $this->markFailedInCache();
        }
        if ($previous === null || $previous['ok'] !== $state['ok'] || $previous['insecure'] !== $state['insecure']) {
            $this->logger->info($state['ok']
                ? sprintf(
                    'Leggerio: own requests for %s go to the local web server %s%s (past any CDN in front of the'
                    . ' shop).',
                    $host,
                    $address,
                    $state['insecure'] ? '; its certificate is not publicly trusted (e.g. Cloudflare Origin CA) and'
                        . ' is not verified on this local connection' : ''
                )
                : sprintf(
                    'Leggerio: own requests for %s use the public address: the local web server %s does not answer'
                    . ' as this shop (%s).',
                    $host,
                    $address,
                    (string)$state['reason']
                ));
        }

        return $state;
    }

    /**
     * Try the verify paths for the URL, with and (where allowed) without certificate checks.
     *
     * @param string $url
     * @param string $host
     * @param int $port
     * @param string $address
     * @param string $key
     * @param string $serviceHost
     * @return array{ok: bool, insecure: bool, reason: string|null}
     */
    private function probePaths(
        string $url,
        string $host,
        int $port,
        string $address,
        string $key,
        string $serviceHost
    ): array {
        // Without certificate checks only to this machine or a private IP literal (security gate T-1): never to a host
        // name (DNS) or a public address, where a machine in between could read the token and keys sent later.
        // A shop behind HTTP Basic sends its login with every warm-up request: then only to this machine.
        $insecureAllowed = self::isLoopback($address)
            || (self::isPrivateIp($address) && $this->config->getOwnHttpAuth() === null);
        $reason = 'no answer';
        foreach (self::verifyUrls($url) as $verifyUrl) {
            foreach ([false, true] as $insecure) {
                if ($insecure && !$insecureAllowed) {
                    break;
                }
                $challenge = bin2hex(random_bytes(32));
                // HTTP Basic credentials of the shop only where nobody else can read them: a checked certificate or
                // this machine.
                $answer = $this->get(
                    $verifyUrl . '?c=' . $challenge,
                    self::curlOptions($host, $port, $address, $insecure),
                    !$insecure || self::isLoopback($address)
                );
                if ($answer['error'] !== null) {
                    $reason = $answer['error'];
                    if (!$insecure && preg_match('/SSL|certificate|TLS/i', $answer['error']) === 1) {
                        continue; // the same path without the certificate check
                    }
                    break;
                }
                if ($answer['status'] === 200) {
                    $expected = hash_hmac(
                        'sha256',
                        SiteVerifier::message($serviceHost, SiteVerifier::normalizeHost($host), $challenge),
                        $key
                    );
                    $body = json_decode($answer['body'], true);
                    if (is_array($body) && is_string($body['sig'] ?? null) && hash_equals($expected, $body['sig'])) {
                        return ['ok' => true, 'insecure' => $insecure, 'reason' => null];
                    }
                    $reason = 'answered, but not as this shop';
                    break;
                }
                $reason = 'HTTP ' . $answer['status'];
                break;
            }
        }

        return ['ok' => false, 'insecure' => false, 'reason' => $reason];
    }

    /**
     * GET with the given cURL options; never throws.
     *
     * @param string $url
     * @param array<int, mixed> $options
     * @param bool $withAuth Send the configured HTTP Basic credentials
     * @return array{status: int, body: string, error: string|null}
     */
    private function get(string $url, array $options, bool $withAuth = true): array
    {
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout(self::PROBE_TIMEOUT);
            $client->setOption(CURLOPT_CONNECTTIMEOUT, self::PROBE_TIMEOUT);
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            foreach ($options as $name => $value) {
                $client->setOption($name, $value);
            }
            $client->setHeaders(['User-Agent' => PageFetcher::DESKTOP_USER_AGENT, 'Accept' => 'application/json']);
            $auth = $withAuth ? $this->config->getOwnHttpAuth() : null;
            if ($auth !== null) {
                $client->setCredentials($auth[0], $auth[1]);
            }
            $client->get($url);

            return ['status' => (int)$client->getStatus(), 'body' => (string)$client->getBody(), 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }
    }

    /**
     * The local address for a URL port: "host:port" of the setting, or 127.0.0.1 with the URL's port.
     *
     * @param int $port
     * @return string
     */
    private function address(int $port): string
    {
        $configured = $this->config->getWarmupOriginAddress();
        if ($configured === null) {
            return self::DEFAULT_ADDRESS . ':' . $port;
        }

        return $configured[0] . ':' . ($configured[1] ?? $port);
    }

    /**
     * Known hosts (read once per process).
     *
     * @return array<string, array{ok: bool, insecure: bool, address: string, at: int, reason: string|null}>
     */
    private function hosts(): array
    {
        if ($this->hosts !== null) {
            return $this->hosts;
        }
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        $hosts = [];
        foreach ((is_array($data) && is_array($data['hosts'] ?? null) ? $data['hosts'] : []) as $host => $state) {
            if (!is_string($host) || !is_array($state)) {
                continue;
            }
            $hosts[$host] = [
                'ok' => (bool)($state['ok'] ?? false),
                'insecure' => (bool)($state['insecure'] ?? false),
                'address' => (string)($state['address'] ?? ''),
                'at' => (int)($state['at'] ?? 0),
                'reason' => is_string($state['reason'] ?? null) ? $state['reason'] : null,
            ];
        }

        return $this->hosts = $hosts;
    }

    /**
     * Keep the state of a host (in the process and in the flag table: one probe per hour across processes).
     *
     * @param string $host
     * @param array{ok: bool, insecure: bool, address: string, at: int, reason: string|null} $state
     * @return void
     */
    private function save(string $host, array $state): void
    {
        $hosts = $this->hosts();
        $hosts[$host] = [
            'ok' => $state['ok'],
            'insecure' => $state['insecure'],
            'address' => $state['address'],
            'at' => $state['at'],
            'reason' => $state['reason'],
        ];
        $this->hosts = $hosts;
        $this->flagManager->saveFlag(self::FLAG_CODE, ['hosts' => $hosts]);
    }

    /**
     * Whether the shop is in maintenance mode (var/.maintenance.flag); never throws.
     *
     * @return bool
     */
    private function isMaintenance(): bool
    {
        try {
            return $this->maintenanceMode !== null && $this->maintenanceMode->isOn();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether the cache was flushed since the last failed probe (its marker is gone); never throws.
     *
     * @return bool
     */
    private function cacheFlushed(): bool
    {
        try {
            return $this->cache !== null && $this->cache->load(self::FAILED_MARKER) === false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Keep the marker of a failed probe (removed by cache:flush); never throws.
     *
     * @return void
     */
    private function markFailedInCache(): void
    {
        try {
            $this->cache?->save('1', self::FAILED_MARKER, [], self::RETRY_FAILED);
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * Host (lower case) and port of an http(s) URL; null for anything else.
     *
     * @param string $url
     * @return array{0: string, 1: int, 2: string}|null host, port, scheme
     */
    public static function target(string $url): ?array // phpcs:ignore Magento2.Functions.StaticFunction
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || preg_match('/^[a-z0-9.-]+$/D', $host) !== 1) {
            return null;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);

        return [$host, $port, $scheme];
    }

    /**
     * The verify URLs to try for a page URL: the root one, then the one under the page's first path segment.
     *
     * @param string $url
     * @return string[]
     */
    public static function verifyUrls(string $url): array // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $target = self::target($url);
        if ($target === null) {
            return [];
        }
        [$host, $port, $scheme] = $target;
        $origin = $scheme . '://' . $host . (($scheme === 'https' && $port === 443) || ($scheme === 'http'
                && $port === 80) ? '' : ':' . $port);
        $urls = [$origin . VerifyRoutePlugin::PATH];
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (preg_match('~^/([A-Za-z0-9_-]{1,64})/~', $path, $m) === 1) {
            $urls[] = $origin . '/' . $m[1] . VerifyRoutePlugin::PATH;
        }

        return $urls;
    }

    /**
     * cURL options of the local route.
     *
     * @param string $host
     * @param int $port
     * @param string $address "host:port" of the local web server
     * @param bool $insecure
     * @return array<int, mixed>
     */
    public static function curlOptions( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $host,
        int $port,
        string $address,
        bool $insecure
    ): array {
        $options = [CURLOPT_CONNECT_TO => [$host . ':' . $port . ':' . $address]];
        if ($insecure) {
            $options[CURLOPT_SSL_VERIFYPEER] = false;
            $options[CURLOPT_SSL_VERIFYHOST] = 0;
        }

        return $options;
    }

    /**
     * Whether "host:port" is a private IP literal: RFC 1918, 100.64.0.0/10, 169.254.0.0/16, fc00::/7, fe80::/10.
     * A host name never is (it is resolved by DNS).
     *
     * @param string $address
     * @return bool
     */
    public static function isPrivateIp(string $address): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $host = trim(strtolower(preg_replace('/:\d+$/', '', $address) ?? ''), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false) {
            return true; // 10/8, 172.16/12, 192.168/16, fc00::/7
        }
        $packed = (string)inet_pton($host);
        if (strlen($packed) === 4) {
            $n = unpack('N', $packed)[1];

            // 100.64.0.0/10 (carrier-grade NAT, Kubernetes), 169.254.0.0/16 (link-local)
            return ($n & 0xFFC00000) === 0x64400000 || ($n & 0xFFFF0000) === 0xA9FE0000;
        }

        return (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80); // fe80::/10
    }

    /**
     * Whether the address is this machine (localhost, ::1, 127.0.0.0/8).
     *
     * @param string $address
     * @return bool
     */
    public static function isLoopback(string $address): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $host = strtolower(preg_replace('/:\d+$/', '', $address) ?? '');
        $host = trim($host, '[]');

        if ($host === 'localhost' || $host === '::1') {
            return true;
        }

        // An IPv4 address of 127.0.0.0/8 only: a host name such as "127.example.com" is not a loopback address.
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.');
    }
}
