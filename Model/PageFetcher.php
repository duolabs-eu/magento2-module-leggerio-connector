<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\HTTP\ClientFactory;

/**
 * GET of a page of the own shop as an anonymous visitor (no cookies), used by the warm-up and greenlight:submit.
 *
 * A request with a token also carries the Varnish warm key (X-GL-Warm, VarnishWarmKey) once it exists, so the VCL
 * snippet of 0.8.2 passes it to Magento uncached and lets the feedback headers through (0.8.2).
 *
 * 0.9.0: every request goes over the local route first when OriginRoute has one for the URL's host (past a CDN in
 * front of the shop); an answer that says the local server is not usable (the connection fails, 401/403/407/429) is
 * repeated on the public URL and the host goes public until its next check. A timeout or a 5xx of one page is that
 * page's answer: returned as it is, the host keeps its route. The result says which route answered.
 */
class PageFetcher
{
    public const DESKTOP_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
        . ' Chrome/124.0.0.0 Safari/537.36 GreenlightWarmup/' . Config::MODULE_VERSION;
    public const MOBILE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15'
        . ' (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1 GreenlightWarmup/' . Config::MODULE_VERSION;
    public const DEFAULT_TIMEOUT = 20;
    public const CONNECT_TIMEOUT = 5;
    // curl's messages for a connection that could not be made (CURLE_COULDNT_RESOLVE_HOST, COULDNT_CONNECT,
    // SSL_CONNECT_ERROR, PEER_FAILED_VERIFICATION, SSL_CACERT); not "Connection reset" or "Recv failure" of one page.
    private const CONNECTION_FAILURE = '~Could not resolve|Failed to connect|Connection refused|SSL certificate'
        . '|SSL connect error|SSL: no alternative certificate|certificate subject name~i';

    /**
     * @param ClientFactory $clientFactory
     * @param Config $config
     * @param VarnishWarmKey $warmKey
     * @param OriginRoute $originRoute
     */
    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Config $config,
        private readonly VarnishWarmKey $warmKey,
        private readonly OriginRoute $originRoute
    ) {
    }

    /**
     * Request a page of the shop (no redirects) and return its status and headers.
     *
     * @param string $url
     * @param string $userAgent
     * @param string|null $token X-GL-Token value
     * @param int $timeout
     * @return array{status: int, headers: array<string, string>, error: string|null, route: string}
     *         status 0 on a network error; header names lowercased; route "local" or "public"
     */
    public function fetch(
        string $url,
        string $userAgent,
        ?string $token = null,
        int $timeout = self::DEFAULT_TIMEOUT
    ): array {
        $local = $this->originRoute->options($url);
        if ($local !== null) {
            $response = $this->request($url, $userAgent, $token, $timeout, $local);
            $refused = self::localRefusal($response['status'], $response['error']);
            if ($refused === null) {
                return $response + ['route' => 'local'];
            }
            $this->originRoute->markFailed($url, $refused);
        }

        return $this->request($url, $userAgent, $token, $timeout, []) + ['route' => 'public'];
    }

    /**
     * Why an answer over the local route means "not usable", or null when it is a real answer of the shop.
     *
     * @param int $status
     * @return string|null
     */
    public static function localRefusal( // phpcs:ignore Magento2.Functions.StaticFunction
        int $status,
        ?string $error = null
    ): ?string {
        if ($status === 0) {
            // Only a failure of the connection itself (refused, unresolvable, TLS) says the local server is not
            // usable; a timeout or another error of one slow page is the shop's answer, not the route's fault (the
            // same server answers the public URL), so it is returned as it is and the host keeps its route.
            return $error !== null && preg_match(self::CONNECTION_FAILURE, $error) === 1 ? $error : null;
        }

        // 5xx is the shop's own answer for that page (the probe proved the server is this shop); only answers
        // that a server other than the shop would give (a login, a proxy, a firewall) send the host public.
        return in_array($status, [401, 403, 407, 429], true) ? 'HTTP ' . $status : null;
    }

    /**
     * Whether an answer came from Cloudflare (Server: cloudflare or a CF-Ray header).
     *
     * @param array<string, string> $headers Lowercased names
     * @return bool
     */
    public static function isCloudflare(array $headers): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return isset($headers['cf-ray']) || strtolower(trim($headers['server'] ?? '')) === 'cloudflare';
    }

    /**
     * One GET with the given extra cURL options.
     *
     * @param string $url
     * @param string $userAgent
     * @param string|null $token
     * @param int $timeout
     * @param array<int, mixed> $options
     * @return array{status: int, headers: array<string, string>, error: string|null}
     */
    private function request(string $url, string $userAgent, ?string $token, int $timeout, array $options): array
    {
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout(max(1, $timeout));
            $client->setOption(CURLOPT_CONNECTTIMEOUT, min(self::CONNECT_TIMEOUT, max(1, $timeout)));
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            foreach ($options as $name => $value) {
                $client->setOption($name, $value);
            }
            $headers = ['User-Agent' => $userAgent, 'Accept' => 'text/html'];
            if ($token !== null) {
                $headers[AccessToken::HEADER] = $token;
                $warmKey = $this->warmKey->get();
                if ($warmKey !== null) {
                    $headers[VarnishWarmKey::HEADER] = $warmKey;
                }
            }
            $client->setHeaders($headers);
            $this->authorize($client);
            $client->get($url);

            $result = [];
            foreach ((array)$client->getHeaders() as $name => $value) {
                $result[strtolower((string)$name)] = is_array($value) ? (string)end($value) : (string)$value;
            }

            return ['status' => (int)$client->getStatus(), 'headers' => $result, 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => 0, 'headers' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Body of a GET (sitemaps); null on any error or non-200 answer.
     *
     * @param string $url
     * @param int $timeout
     * @return string|null
     */
    public function fetchBody(string $url, int $timeout = self::DEFAULT_TIMEOUT): ?string
    {
        $local = $this->originRoute->options($url);
        if ($local !== null) {
            $answer = $this->body($url, $timeout, $local);
            $refused = self::localRefusal($answer[0], $answer[2]);
            if ($refused === null) {
                return $answer[0] === 200 ? $answer[1] : null;
            }
            $this->originRoute->markFailed($url, $refused);
        }
        $answer = $this->body($url, $timeout, []);

        return $answer[0] === 200 ? $answer[1] : null;
    }

    /**
     * Status and body of one GET (status 0 on an error).
     *
     * @param string $url
     * @param int $timeout
     * @param array<int, mixed> $options
     * @return array{0: int, 1: string, 2: string|null} status, body, error
     */
    private function body(string $url, int $timeout, array $options): array
    {
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout($timeout);
            $client->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            foreach ($options as $name => $value) {
                $client->setOption($name, $value);
            }
            $client->setHeaders(['User-Agent' => self::DESKTOP_USER_AGENT]);
            $this->authorize($client);
            $client->get($url);

            return [(int)$client->getStatus(), (string)$client->getBody(), null];
        } catch (\Throwable $e) {
            return [0, '', $e->getMessage()];
        }
    }

    /**
     * Password-protected shops (staging): send the configured HTTP Basic login with the module's own requests.
     *
     * @param \Magento\Framework\HTTP\ClientInterface $client
     * @return void
     */
    private function authorize($client): void
    {
        $auth = $this->config->getOwnHttpAuth();
        if ($auth !== null) {
            $client->setCredentials($auth[0], $auth[1]);
        }
    }
}
