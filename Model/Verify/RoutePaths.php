<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Verify;

use DuoLabs\LeggerioConnector\Model\StoreHosts;
use Magento\Config\App\Config\Type\System as SystemConfig;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Request paths that answer GET /greenlight/verify: "<path of a base URL>greenlight/verify" for the secure and unsecure
 * base URL of every active store view (and of the default scope), e.g. "/de/greenlight/verify" when a store's base URL
 * is "https://shop.tld/de/"; with store codes in URLs (web/url/use_store, not in single store mode) also
 * "<base path><store code>/greenlight/verify".
 *
 * Read before Magento loads the area (see VerifyRoutePlugin), so only area-independent services are used, and the
 * result is only ever used on a request that the plugin answers itself (Magento never routes it):
 * - store codes: one query on the `store` table (no Store models, no StoreManager / store resolver, no session);
 * - base URLs and use_store: ScopeConfigInterface with the store code as a string, which reads the "system" config
 *   (database, app/etc/config.php and env.php, placeholders resolved) without resolving a current store.
 * The hosts of the same base URLs (lower case, no port, no trailing dot) are the hosts the route signs for: a request
 * with any other Host header gets the invalid answer (isAllowedHost). Store codes, hosts and the host normalisation
 * come from StoreHosts (shared with the warm-up and the cleanup, which use the store views' hosts only); the default
 * scope's hosts are added when that scope's base URLs are usable themselves. When StoreHosts::getHosts() is null
 * (unknown: e.g. a {{base_url}} base URL, which Magento resolves to the request's own Host header, so any Host would
 * match) no host is allowed and every request gets the invalid answer.
 *
 * Paths and hosts are cached together in one entry of the configuration cache type (tags CONFIG and config_scopes),
 * so they are rebuilt when the configuration or the stores change and a verify call normally costs one cache read
 * per check. A build reads the raw system config at most once (StoreHosts::hostsWithDefault()). A failed read
 * (database, cache or configuration error) is cached as StoreHosts' short-lived failed marker (FAILED_TTL seconds,
 * same tags): until it expires every path and host is refused without reading anything again. The plugin asks only
 * after the rate limit (VerifyRoutePlugin), so a limited request never gets here.
 */
class RoutePaths
{
    public const CACHE_ID = 'leggerio_connector_verify_paths';
    public const SUFFIX = 'greenlight/verify';
    public const XML_PATH_UNSECURE_BASE_URL = StoreHosts::XML_PATH_UNSECURE_BASE_URL;
    public const XML_PATH_SECURE_BASE_URL = StoreHosts::XML_PATH_SECURE_BASE_URL;
    public const XML_PATH_USE_STORE = 'web/url/use_store';
    public const XML_PATH_SINGLE_STORE_MODE = 'general/single_store_mode/enabled';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param ConfigCache $cache
     * @param StoreHosts $storeHosts
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ConfigCache $cache,
        private readonly StoreHosts $storeHosts
    ) {
    }

    /**
     * Whether the path is one of the shop's base URL paths of the verify route.
     *
     * @param string $path URL path of the request (no query string)
     * @return bool
     */
    public function isAllowed(string $path): bool
    {
        return in_array($path, $this->getPaths(), true);
    }

    /**
     * Whether the host is one of the shop's base URL hosts.
     *
     * @param string $host Normalised request host (SiteVerifier::normalizeHost: lower case, no port, no trailing dot)
     * @return bool
     */
    public function isAllowedHost(string $host): bool
    {
        return preg_match(StoreHosts::HOST_PATTERN, $host) === 1 && in_array($host, $this->getHosts(), true);
    }

    /**
     * Allowed request paths of the verify route.
     *
     * @return string[]
     */
    public function getPaths(): array
    {
        return $this->load()['paths'];
    }

    /**
     * Hosts of the secure and unsecure base URLs of the default scope and the active store views.
     *
     * @return string[]
     */
    public function getHosts(): array
    {
        return $this->load()['hosts'];
    }

    /**
     * Allowed paths and hosts from the cache, or built and cached.
     *
     * @return array{paths: string[], hosts: string[]}
     */
    private function load(): array
    {
        try {
            $cached = $this->cache->load(self::CACHE_ID);
        } catch (\Throwable) {
            $cached = false;
        }
        if (is_string($cached) && $this->storeHosts->isFailedMarkerActive($cached)) {
            return ['paths' => [], 'hosts' => []];
        }
        if (is_string($cached)) {
            $data = json_decode($cached, true);
            // An entry without "hosts" (written by an older version) is rebuilt.
            if (is_array($data) && is_array($data['paths'] ?? null) && is_array($data['hosts'] ?? null)) {
                return [
                    'paths' => array_values(array_filter($data['paths'], 'is_string')),
                    'hosts' => array_values(array_filter($data['hosts'], 'is_string')),
                ];
            }
        }
        try {
            $data = $this->build();
        } catch (\Throwable) {
            // Read failure: refuse everything and do not read again for StoreHosts::FAILED_TTL seconds.
            $this->storeHosts->saveFailedMarker(self::CACHE_ID);

            return ['paths' => [], 'hosts' => []];
        }
        if ($data === null) {
            // Hosts unknown: no host is allowed (uniform invalid answer). Not cached: StoreHosts caches its own
            // unknown or failed-read marker, so the next call is one more cache read and no configuration read.
            return ['paths' => [], 'hosts' => []];
        }
        // config_scopes: an admin config save (reinit) cleans only this tag; store saves clean the whole type.
        $this->cache->save(
            (string)json_encode($data),
            self::CACHE_ID,
            [ConfigCache::CACHE_TAG, SystemConfig::CACHE_TAG]
        );

        return $data;
    }

    /**
     * Build the allowed paths and hosts; null when the store hosts are unknown.
     *
     * Null when the store hosts are unknown (StoreHosts::getHosts(): e.g. a {{base_url}} base URL, which Magento
     * resolves to the request's own Host header).
     *
     * @return array{paths: string[], hosts: string[]}|null
     */
    private function build(): ?array
    {
        // One read of the raw system config at most (shared by the store and the default scope's hosts).
        $storeHosts = $this->storeHosts->hostsWithDefault();
        if ($storeHosts === null) {
            return null;
        }
        $paths = [];
        // The default scope's hosts count only when they are usable themselves (no {{base_url}}).
        $hosts = array_merge($storeHosts['stores'], $storeHosts['default'] ?? []);
        $singleStore = $this->scopeConfig->isSetFlag(self::XML_PATH_SINGLE_STORE_MODE);
        foreach ($this->basePaths(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null) as $basePath) {
            $paths[] = $basePath . self::SUFFIX;
        }
        foreach ($this->storeHosts->activeStoreCodes() as $code) {
            $useStore = !$singleStore && $this->scopeConfig->isSetFlag(self::XML_PATH_USE_STORE, 'store', $code);
            foreach ($this->basePaths('store', $code) as $basePath) {
                $paths[] = $basePath . self::SUFFIX;
                if ($useStore) {
                    $paths[] = $basePath . $code . '/' . self::SUFFIX;
                }
            }
        }
        $paths = array_values(array_unique($paths));
        sort($paths);
        $hosts = array_values(array_unique($hosts));
        sort($hosts);

        return ['paths' => $paths, 'hosts' => $hosts];
    }

    /**
     * Paths of the secure and unsecure base URLs of a scope, each starting and ending with "/".
     *
     * @param string $scope
     * @param string|null $code
     * @return string[]
     */
    private function basePaths(string $scope, ?string $code): array
    {
        $result = [];
        foreach ([self::XML_PATH_UNSECURE_BASE_URL, self::XML_PATH_SECURE_BASE_URL] as $xmlPath) {
            $path = self::urlPath((string)$this->scopeConfig->getValue($xmlPath, $scope, $code));
            if ($path !== null) {
                $result[] = $path;
            }
        }

        return array_unique($result);
    }

    /**
     * Path of an absolute http(s) base URL with leading and trailing "/", null when the value is not such a URL.
     *
     * @param string $url
     * @return string|null
     */
    public static function urlPath( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url
    ): ?string {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        ) {
            return null;
        }
        $path = '/' . trim((string)($parts['path'] ?? ''), '/') . '/';

        return $path === '//' ? '/' : $path;
    }

    /**
     * Host of an absolute http(s) base URL: lower case, without port and trailing dot; null when the value is not
     * such a URL or the host is not a plain name / IPv4 address ([a-z0-9.-]). See StoreHosts::urlHost().
     *
     * @param string $url
     * @return string|null
     */
    public static function urlHost( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url
    ): ?string {
        return StoreHosts::urlHost($url);
    }
}
