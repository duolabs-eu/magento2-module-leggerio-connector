<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Config\App\Config\Type\System as SystemConfig;
use Magento\Config\App\Config\Type\System\Reader as SystemReader;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Hosts of the shop: the hosts of the secure and unsecure base URLs (web/secure/base_url, web/unsecure/base_url) of
 * the active store views, lower case, without port and trailing dot, IDN hosts as punycode. A page whose URL has any
 * other host (a site that moved to a new domain keeps rows of the old one) is never submitted by the module itself
 * (warm-up, greenlight:submit) and is removed by the cleanup (PageCleaner, Warmer); the service would refuse it
 * (422 invalid_url). The same set is the set of hosts /greenlight/verify signs for (RoutePaths).
 *
 * Read like RoutePaths: store codes with one query on the `store` table, base URLs through ScopeConfigInterface with
 * the store code as a string (no current store, no StoreManager), cached in the configuration cache type with the
 * tags CONFIG and config_scopes, so an admin config save or a store change rebuilds it.
 *
 * {{base_url}}: ScopeConfigInterface returns the values after Magento's placeholder post-processing
 * (Magento\Store\Model\Config\Placeholder), which replaces {{base_url}} with Request::getDistroBaseUrl(): the Host of
 * the current web request (any client can send any Host) or http://localhost/ in CLI and cron, and that result is
 * stored in the config cache. It is not a host of the shop, so the raw (unprocessed) values are read too, from
 * Magento\Config\App\Config\Type\System\Reader: read() is the "system" config of all sources (config.xml,
 * core_config_data, app/etc/config.php and env.php, CONFIG__ environment variables) after the scope fallback
 * (default -> website -> store view) and before the post-processors (placeholders). Same class and behaviour in
 * Magento 2.4.8 and 2.4.9. Magento's own default (Magento_Store config.xml) of web/unsecure/base_url is {{base_url}}:
 * a shop that never saved a real base URL has no known hosts.
 *
 * getHosts() is null ("unknown") unless EVERY active store view gives a host for both its secure and its unsecure
 * base URL: a raw value with {{base_url}}, a processed value that still has a {{...}} placeholder, a value that is
 * not an absolute http(s) URL with a plain host (IPv6 literal, garbage), processed and raw values with different
 * hosts (a stale config cache after a direct database edit) or a missing raw value make the whole set
 * unknown, and so do no active store view and a failure to read the configuration or the store table. A partial set
 * would make the rows of the skipped store view look foreign. Callers then do nothing that depends on the hosts
 * (fail safe: no row is deleted, /greenlight/verify refuses every host). An unknown set caused by the configuration
 * is cached like a known one (a marker entry). A failed read (database or cache error) is cached as a short-lived
 * marker ({"failed":<unix time until>}, FAILED_TTL seconds, same tags), so repeated failures (e.g. unauthenticated
 * /greenlight/verify requests while the database struggles) do not re-read the whole system config every time; after
 * FAILED_TTL the next call reads again. A cache entry that is not a non-empty list of valid hosts (one invalid entry
 * is enough) is corrupt: it is ignored and the set rebuilt.
 */
class StoreHosts
{
    public const CACHE_ID = 'leggerio_connector_store_hosts';
    public const XML_PATH_UNSECURE_BASE_URL = 'web/unsecure/base_url';
    public const XML_PATH_SECURE_BASE_URL = 'web/secure/base_url';
    /** A host as compared: a plain name (IDN as punycode) or IPv4 address. */
    public const HOST_PATTERN = '/^[a-z0-9.-]+$/D';
    /** Cache entry of a set that the configuration makes unknown. */
    public const UNKNOWN = '{"unknown":true}';
    /** Seconds a failed read is cached as unknown ({"failed":<unix time until>}) before it is retried. */
    public const FAILED_TTL = 60;

    /** @var string[]|null Hosts read in this process */
    private ?array $hosts = null;
    /** @var string[]|null Active store codes read in this process */
    private ?array $codes = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param ResourceConnection $resource
     * @param ConfigCache $cache
     * @param LoggerInterface $logger
     * @param SystemReader $systemReader Raw "system" config (before the placeholder post-processing)
     * @param Clock $clock
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resource,
        private readonly ConfigCache $cache,
        private readonly LoggerInterface $logger,
        private readonly SystemReader $systemReader,
        private readonly Clock $clock
    ) {
    }

    /**
     * Hosts of the base URLs of the active store views, sorted; null when they cannot be known (see the class comment).
     *
     * @return string[]|null
     */
    public function getHosts(): ?array
    {
        $raw = null;

        return $this->loadHosts($raw);
    }

    /**
     * The store view hosts (getHosts()) and the hosts of the default scope's base URLs (null when not usable, see
     * scopeHosts()), with at most one read of the raw "system" config: the one of the store hosts' build, else one for
     * the default scope. Null when the store hosts are unknown (the default scope is then not read).
     *
     * @return array{stores: string[], default: string[]|null}|null
     */
    public function hostsWithDefault(): ?array
    {
        $raw = null;
        $hosts = $this->loadHosts($raw);
        if ($hosts === null) {
            return null;
        }

        return ['stores' => $hosts, 'default' => $this->hostsOf($raw ?? $this->readRaw(), 'default', null)];
    }

    /**
     * Hosts of the store views from memory, the cache or a new build; null when unknown.
     *
     * @param array<string,mixed>|null $raw Set to the raw "system" config when this call read it (a build)
     * @return string[]|null
     */
    private function loadHosts(?array &$raw): ?array
    {
        if ($this->hosts !== null) {
            return $this->hosts;
        }
        try {
            $cached = $this->cache->load(self::CACHE_ID);
            if ($cached === self::UNKNOWN || (is_string($cached) && $this->isFailedMarkerActive($cached))) {
                return null;
            }
            if (is_string($cached)) {
                $hosts = self::cachedHosts($cached);
                if ($hosts !== null) {
                    return $this->hosts = $hosts;
                }
                // Corrupt entry (not a list, empty, or ANY invalid host): never trusted in part, rebuilt.
            }
            $hosts = $this->build($raw);
            // config_scopes: an admin config save (reinit) cleans only this tag; store saves clean the whole type.
            $this->cache->save(
                $hosts === null ? self::UNKNOWN : (string)json_encode($hosts),
                self::CACHE_ID,
                [ConfigCache::CACHE_TAG, SystemConfig::CACHE_TAG]
            );

            return $this->hosts = $hosts;
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read the store view hosts: ' . $e->getMessage());
            $this->saveFailedMarker(self::CACHE_ID);

            return null;
        }
    }

    /**
     * Cache a failed read as unknown for FAILED_TTL seconds (tags CONFIG and config_scopes); a cache error is ignored.
     *
     * @param string $cacheId
     * @return void
     */
    public function saveFailedMarker(string $cacheId): void
    {
        try {
            $this->cache->save(
                (string)json_encode(['failed' => $this->clock->now() + self::FAILED_TTL]),
                $cacheId,
                [ConfigCache::CACHE_TAG, SystemConfig::CACHE_TAG],
                self::FAILED_TTL
            );
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- cache write is optional
            // Nothing cached: the next call reads again.
        }
    }

    /**
     * Whether the cache entry is a failed-read marker that has not expired yet.
     *
     * The entry is a failed-read marker (saveFailedMarker()) that has not expired yet. An expired marker (a cache
     * backend that ignores the lifetime) is not: the set is read again.
     *
     * @param string $cached
     * @return bool
     */
    public function isFailedMarkerActive(string $cached): bool
    {
        if (!str_starts_with($cached, '{"failed":')) {
            return false;
        }
        $data = json_decode($cached, true);

        return is_array($data) && is_int($data['failed'] ?? null) && $this->clock->now() < $data['failed'];
    }

    /**
     * Hosts of a cache entry; null when the entry is corrupt in any way.
     *
     * Hosts of a cache entry: a non-empty JSON list of valid hosts; null when the entry is corrupt in any way (one
     * invalid entry makes the whole list untrusted).
     *
     * @param string $cached
     * @return string[]|null
     */
    private static function cachedHosts( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $cached
    ): ?array {
        $data = json_decode($cached, true);
        if (!is_array($data) || !array_is_list($data) || $data === []) {
            return null;
        }
        foreach ($data as $host) {
            if (!is_string($host) || preg_match(self::HOST_PATTERN, $host) !== 1) {
                return null;
            }
        }

        return $data;
    }

    /**
     * Build the host set of the active store views from the configuration; null when unknown.
     *
     * @param array<string,mixed>|null $raw Set to the raw "system" config read for the build (for hostsWithDefault())
     * @return string[]|null Null when the configuration makes the set unknown (logged)
     */
    private function build(?array &$raw): ?array
    {
        $codes = $this->activeStoreCodes();
        if ($codes === []) {
            $this->logger->warning('Leggerio: no active store view; store hosts unknown.');

            return null;
        }
        // Local: the whole raw "system" config is not kept after the build.
        $raw = $this->readRaw();
        $hosts = [];
        foreach ($codes as $code) {
            $scopeHosts = $this->hostsOf($raw, 'store', $code);
            if ($scopeHosts === null) {
                $this->logger->warning(sprintf(
                    'Leggerio: store view "%s" has no usable secure and unsecure base URL (unset, {{base_url}}'
                    . ' placeholder, not an http(s) URL with a plain host, or the cached config disagrees with the'
                    . ' stored one: flush the config cache); store hosts unknown: the foreign-host cleanup and'
                    . ' /greenlight/verify do nothing until real base URLs are saved.',
                    $code
                ));

                return null;
            }
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge -- a few hosts per store view
            $hosts = array_merge($hosts, $scopeHosts);
        }
        $hosts = array_values(array_unique($hosts));
        sort($hosts);

        return $hosts;
    }

    /**
     * The URL's host is one of $hosts. A URL that is not an absolute http(s) URL with a plain host never is.
     *
     * @param string $url
     * @param string[] $hosts From getHosts()
     * @return bool
     */
    public static function hasHost( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url,
        array $hosts
    ): bool {
        $host = self::urlHost($url);

        return $host !== null && in_array($host, $hosts, true);
    }

    /**
     * Hosts of the secure and unsecure base URLs of a scope; null unless both give a host, neither comes from a
     * {{base_url}} placeholder (raw value) or still has a placeholder (processed value), and the processed and raw
     * values give the same host (see hostsOf()). Reads the raw config on each call (not kept).
     *
     * @param string $scope "default" or "store"
     * @param string|null $code Store code (as a string: no current-store resolution)
     * @return string[]|null
     */
    public function scopeHosts(string $scope, ?string $code): ?array
    {
        return $this->hostsOf($this->readRaw(), $scope, $code);
    }

    /**
     * Hosts of a scope's base URLs, only when the processed and raw values agree.
     *
     * The processed value (ScopeConfigInterface, from the config cache) and the raw value must give the same host:
     * they disagree e.g. after a direct database edit without a cache flush, and then neither is trusted. A raw
     * {{unsecure_base_url}} / {{secure_base_url}} is resolved from the raw value of that path in the same scope, as
     * Magento's placeholder processor does; any other placeholder left in the raw value makes the host unknown.
     *
     * @param array<string,mixed> $raw Raw "system" config
     * @param string $scope
     * @param string|null $code
     * @return string[]|null
     */
    private function hostsOf(array $raw, string $scope, ?string $code): ?array
    {
        $rawScope = $scope === 'store' ? $raw['stores'][(string)$code] ?? null : $raw['default'] ?? null;
        if (!is_array($rawScope)) {
            return null;
        }
        $rawBase = [
            '{{unsecure_base_url}}' => self::valueAt($rawScope, self::XML_PATH_UNSECURE_BASE_URL),
            '{{secure_base_url}}' => self::valueAt($rawScope, self::XML_PATH_SECURE_BASE_URL),
        ];
        $result = [];
        foreach ([self::XML_PATH_UNSECURE_BASE_URL, self::XML_PATH_SECURE_BASE_URL] as $xmlPath) {
            $rawValue = self::valueAt($rawScope, $xmlPath);
            if (!is_string($rawValue) || str_contains($rawValue, '{{base_url}}')) {
                return null;
            }
            foreach ($rawBase as $placeholder => $base) {
                if (is_string($base) && !str_contains($base, '{{')) {
                    $rawValue = str_replace($placeholder, $base, $rawValue);
                }
            }
            $rawHost = str_contains($rawValue, '{{') ? null : self::urlHost($rawValue);
            $value = (string)$this->scopeConfig->getValue($xmlPath, $scope, $code);
            $host = str_contains($value, '{{') ? null : self::urlHost($value);
            if ($host === null || $host !== $rawHost) {
                return null;
            }
            $result[] = $host;
        }

        return array_values(array_unique($result));
    }

    /**
     * Codes of the active store views (not the admin store): one query on the `store` table.
     *
     * @return string[]
     */
    public function activeStoreCodes(): array
    {
        if ($this->codes !== null) {
            return $this->codes;
        }
        $connection = $this->resource->getConnection();
        $codes = $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('store'), ['code'])
                ->where('store_id > ?', 0)
                ->where('is_active = ?', 1)
        );

        return $this->codes = array_values(
            array_filter(array_map('strval', $codes), static fn ($code) => $code !== '')
        );
    }

    /**
     * Host of an absolute http(s) URL: lower case, without port and trailing dot, an IDN host (Unicode or
     * percent-encoded UTF-8) as punycode when the intl extension is loaded; null when the value is not such a URL or
     * the host is not a plain name / IPv4 address ([a-z0-9.-]) after that.
     *
     * @param string $url
     * @return string|null
     */
    public static function urlHost( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url
    ): ?string {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        ) {
            return null;
        }
        $host = (string)$parts['host'];
        if (str_contains($host, '%')) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes a host string for comparison, no request
            $host = rawurldecode($host);
        }
        if (preg_match('/[^\x00-\x7f]/', $host) === 1 && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii(rtrim($host, '.'), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $host = is_string($ascii) ? $ascii : '';
        }
        $host = rtrim(strtolower($host), '.');

        return preg_match(self::HOST_PATTERN, $host) === 1 ? $host : null;
    }

    /**
     * Raw "system" configuration after the scope fallback, before placeholder processing.
     *
     * Raw "system" config after the scope fallback, before the placeholder post-processing. Not kept in a property:
     * the whole system config would stay in memory for the process lifetime.
     *
     * @return array<string, mixed>
     */
    private function readRaw(): array
    {
        $raw = $this->systemReader->read();

        return is_array($raw) ? $raw : [];
    }

    /**
     * Value at a slash-separated path of a nested array, or null.
     *
     * @param array<string,mixed> $data
     * @param string $path "a/b/c"
     * @return mixed
     */
    private static function valueAt( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        array $data,
        string $path
    ): mixed {
        foreach (explode('/', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }
}
