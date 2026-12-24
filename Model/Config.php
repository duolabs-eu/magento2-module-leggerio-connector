<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;

/**
 * Module configuration (default scope only: the service is global for the installation).
 */
class Config
{
    public const XML_PATH_ENABLED = 'greenlight/general/enabled';
    public const XML_PATH_SERVICE_URL = 'greenlight/general/service_url';
    public const XML_PATH_API_KEY = 'greenlight/general/api_key';
    public const XML_PATH_SOFT_PURGE = 'greenlight/general/soft_purge';
    public const XML_PATH_DELIVERY = 'greenlight/general/delivery';
    /** Hidden switch (no admin field, default 0): only with 1 a stored "proxy" delivery value is honoured. */
    public const XML_PATH_PROXY_ALLOWED = 'greenlight/general/proxy_allowed';
    public const XML_PATH_CSP_EXTERNAL = 'greenlight/general/csp_external';
    public const XML_PATH_WARMUP_PAGES_PER_MINUTE = 'greenlight/warmup/pages_per_minute';
    /** 0.9.0: the module's own requests go to the local web server (bypassing a CDN such as Cloudflare). */
    public const XML_PATH_WARMUP_LOCAL_ROUTE = 'greenlight/warmup/local_route';
    /** 0.9.0: address of the local web server, "host" or "host:port" (empty: 127.0.0.1, the URL's port). */
    public const XML_PATH_WARMUP_ORIGIN_ADDRESS = 'greenlight/warmup/origin_address';
    public const XML_PATH_WARMUP_REWARM_ON_CHANGE = 'greenlight/warmup/rewarm_on_change';
    public const XML_PATH_WARMUP_AUTO_AFTER_FLUSH = 'greenlight/warmup/auto_after_flush';
    public const XML_PATH_WARMUP_HTTP_USER = 'greenlight/warmup/http_user';
    public const XML_PATH_WARMUP_HTTP_PASSWORD = 'greenlight/warmup/http_password';
    public const XML_PATH_ASSETS_LOCAL = 'greenlight/assets/local';
    public const XML_PATH_ASSETS_RETENTION_DAYS = 'greenlight/assets/retention_days';
    public const XML_PATH_ASSETS_FONT_SUBSET = 'greenlight/assets/font_subset';
    public const XML_PATH_ORIGIN_KEEP_ON_FLUSH = 'greenlight/origin/keep_on_flush';
    public const XML_PATH_ORIGIN_STALE_MAX_HOURS = 'greenlight/origin/stale_max_hours';
    public const XML_PATH_ORIGIN_COPY_LIFETIME_HOURS = 'greenlight/origin/copy_lifetime_hours';
    public const XML_PATH_ORIGIN_VARNISH_MAX_COPY_AGE_HOURS = 'greenlight/origin/varnish_max_copy_age_hours';
    /** 0.9.4: rows of the price index a full price reindex compares (PriceSnapshot); above it every page goes stale. */
    public const XML_PATH_ORIGIN_PRICE_SNAPSHOT_MAX_ROWS = 'greenlight/origin/price_snapshot_max_rows';
    public const XML_PATH_ORIGIN_OFF_COOKIES = 'greenlight/origin/off_cookies';
    public const XML_PATH_ORIGIN_QUERY_PARAMS = 'greenlight/origin/query_params';
    public const XML_PATH_ORIGIN_NEW_PAGES_PER_MINUTE = 'greenlight/origin/new_pages_per_minute';
    public const XML_PATH_ORIGIN_NEW_PAGES_PER_CLIENT = 'greenlight/origin/new_pages_per_client';
    public const XML_PATH_ORIGIN_PATHS = 'greenlight/origin/paths';
    public const XML_PATH_ORIGIN_CLEANUP_DAYS = 'greenlight/origin/cleanup_days';
    public const XML_PATH_ORIGIN_CLEANUP_ROWS = 'greenlight/origin/cleanup_rows';
    public const XML_PATH_ORIGIN_VARIANTS_PER_PATH = 'greenlight/origin/variants_per_path';
    public const XML_PATH_RUM_ENABLED = 'greenlight/field/rum_enabled';
    public const XML_PATH_RUM_SAMPLE = 'greenlight/field/rum_sample';
    public const XML_PATH_RUM_WAIT_CONSENT = 'greenlight/field/rum_wait_consent';
    /** Lab measurements "before and after" on the service (client consent, 0.8.0; default no). */
    public const XML_PATH_MEASURE_ENABLED = 'greenlight/field/measure_enabled';
    public const XML_PATH_EXPERIMENT_ENABLED = 'greenlight/field/experiment_enabled';
    public const XML_PATH_HOLDOUT_PERCENT = 'greenlight/field/holdout_percent';
    /**
     * Whether the site's plan includes the split test (feature "experiment" in GET /__gl/api/status), written by
     * PlanFeatures, never in the admin. Default 1: a service without `features` keeps the switch as it is.
     */
    public const XML_PATH_EXPERIMENT_IN_PLAN = 'greenlight/field/experiment_in_plan';

    /** Magento\PageCache\Model\Config::XML_PAGECACHE_TYPE and ::VARNISH (read here without that dependency) */
    public const XML_PATH_CACHING_APPLICATION = 'system/full_page_cache/caching_application';
    public const CACHING_VARNISH = 2;

    public const DELIVERY_ORIGIN = 'origin';
    public const DELIVERY_PROXY = 'proxy';

    public const DEFAULT_PAGES_PER_MINUTE = 10;
    public const MAX_PAGES_PER_MINUTE = 1000;
    public const DEFAULT_ASSETS_RETENTION_DAYS = 30;
    public const MAX_ASSETS_RETENTION_DAYS = 3650;
    public const DEFAULT_STALE_MAX_HOURS = 6;
    public const MAX_STALE_MAX_HOURS = 720;
    public const DEFAULT_COPY_LIFETIME_HOURS = 168;
    public const MAX_COPY_LIFETIME_HOURS = 87600;
    public const DEFAULT_VARNISH_MAX_COPY_AGE_HOURS = 20;
    public const DEFAULT_PRICE_SNAPSHOT_MAX_ROWS = 500000;
    public const DEFAULT_RUM_SAMPLE = 100;
    public const DEFAULT_HOLDOUT_PERCENT = 10;
    public const MAX_HOLDOUT_PERCENT = 50;
    public const MAX_OFF_COOKIES = 20;
    /** Query parameters that make a distinct page when greenlight/origin/query_params is empty (etc/config.xml). */
    public const DEFAULT_QUERY_PARAMS = [
        'p', 'product_list_order', 'product_list_dir', 'product_list_mode', 'product_list_limit',
        'cat', 'price', 'color', 'size', 'manufacturer',
    ];
    public const MAX_QUERY_PARAMS = 200;
    /** Query parameter names the module accepts in query_params. */
    public const QUERY_PARAM_PATTERN = '/^[a-z0-9_.\-]{1,64}$/';
    public const DEFAULT_NEW_PAGES_PER_MINUTE = 60;
    public const MAX_NEW_PAGES_PER_MINUTE = 100000;
    public const DEFAULT_NEW_PAGES_PER_CLIENT = 10;
    /**
     * Storefront paths without a URL rewrite that are pages of their own (greenlight/origin/paths empty). Search
     * results (catalogsearch/result/ and the parameter q) are not in the defaults since 0.8.9: their URL and HTML
     * carry what a visitor typed; a shop adds them in the settings to have them optimized.
     */
    public const DEFAULT_PATHS = ['contact/'];
    public const MAX_PATHS = 100;
    /** A path of greenlight/origin/paths: relative to the store base URL, no blanks, optional trailing "*". */
    public const PATH_PATTERN = '#^[A-Za-z0-9_.~\-/]{1,255}\*?$#';
    public const DEFAULT_CLEANUP_DAYS = 30;
    public const MAX_CLEANUP_DAYS = 3650;
    public const DEFAULT_CLEANUP_ROWS = 1000;
    public const MAX_CLEANUP_ROWS = 100000;
    public const DEFAULT_VARIANTS_PER_PATH = 30;
    public const MAX_VARIANTS_PER_PATH = 100000;
    /** Cookie names the module accepts in off_cookies (RFC 6265 token characters that are safe in a VCL regex). */
    public const COOKIE_NAME_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/';

    /**
     * Module version reported to the service (keep in sync with composer.json).
     */
    public const MODULE_VERSION = '0.9.4';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Whether the connector is enabled.
     *
     * @return bool
     */
    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED);
    }

    /**
     * Service base URL without trailing slash, or empty string if not set or not allowed (isAllowedServiceUrl()).
     *
     * @return string
     */
    public function getServiceUrl(): string
    {
        $url = rtrim(trim((string)$this->scopeConfig->getValue(self::XML_PATH_SERVICE_URL)), '/');

        return self::isAllowedServiceUrl($url) ? $url : '';
    }

    /**
     * Whether a service URL may be used: https, or http only for a local host (localhost, 127.0.0.1, [::1],
     * *.localhost, *.test: development and the stand). The API key and the page HTML are sent there, so a plain http
     * address on the network is refused (the saved value is checked by Config\Backend\ServiceUrl too).
     *
     * @param string $url
     * @return bool
     */
    public static function isAllowedServiceUrl( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url
    ): bool {
        // No spaces, control characters or backslashes (some clients read "\" as "/": http://evil\@localhost).
        if ($url === '' || preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url)) {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!preg_match('/^(?:\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)$/', $host)) {
            return false;
        }
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme !== 'http' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    /**
     * Host of the service URL, lower case, with the port when it is not the scheme's default ("gl.example.com",
     * "gl.example.com:8443"); empty string when no valid service URL is set. A licence lease must name this site.
     *
     * @return string
     */
    public function getServiceHost(): string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($this->getServiceUrl());
        if (!is_array($parts) || empty($parts['host']) || !preg_match('/^[A-Za-z0-9.-]+$/', $parts['host'])) {
            return '';
        }
        $host = strtolower($parts['host']);
        $scheme = strtolower((string)($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? (int)$parts['port'] : null;
        if ($port !== null && !($scheme === 'https' && $port === 443) && !($scheme === 'http' && $port === 80)) {
            $host .= ':' . $port;
        }

        return $host;
    }

    /**
     * Decrypted API key.
     *
     * @return string
     */
    public function getApiKey(): string
    {
        $encrypted = (string)$this->scopeConfig->getValue(self::XML_PATH_API_KEY);
        if ($encrypted === '') {
            return '';
        }

        return trim($this->encryptor->decrypt($encrypted));
    }

    /**
     * Whether purges keep the copies as stale instead of deleting them (default yes).
     *
     * @return bool
     */
    public function isSoftPurge(): bool
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_SOFT_PURGE);

        // Default is "yes": an unset value must not switch the service to hard deletion.
        return $value === null || $value === '' ? true : (bool)(int)$value;
    }

    /**
     * Service URL and key are present (the "enabled" flag is a separate concern).
     *
     * @return bool
     */
    public function isConfigured(): bool
    {
        return $this->getServiceUrl() !== '' && $this->getApiKey() !== '';
    }

    /**
     * Whether another layer adds a Content-Security-Policy that Magento does not see.
     *
     * Another layer (nginx, Varnish, a CDN) adds a Content-Security-Policy that Magento does not see: the module
     * cannot tell the final headers of a page, so it does not send the "csp" field (policy unknown).
     *
     * @return bool
     */
    public function isCspExternal(): bool
    {
        return (bool)(int)$this->scopeConfig->getValue(self::XML_PATH_CSP_EXTERNAL);
    }

    /**
     * Delivery mode: always "origin" (0.8.3: the Delivery Mode setting is gone, proxy delivery is off).
     *
     * Only with the hidden greenlight/general/proxy_allowed = 1 a stored "proxy" value is honoured as before;
     * without it a shop that had "proxy" stored switches to origin by itself.
     *
     * @return string
     */
    public function getDeliveryMode(): string
    {
        if ((int)$this->scopeConfig->getValue(self::XML_PATH_PROXY_ALLOWED) !== 1) {
            return self::DELIVERY_ORIGIN;
        }
        $value = trim((string)$this->scopeConfig->getValue(self::XML_PATH_DELIVERY));

        return $value === self::DELIVERY_PROXY ? self::DELIVERY_PROXY : self::DELIVERY_ORIGIN;
    }

    /**
     * The configured delivery mode is "origin" (regardless of the enabled flag).
     *
     * @return bool
     */
    public function isOriginMode(): bool
    {
        return $this->getDeliveryMode() === self::DELIVERY_ORIGIN;
    }

    /**
     * Connector enabled and delivery mode "origin": optimized copies are served by this module.
     *
     * @return bool
     */
    public function isOriginActive(): bool
    {
        return $this->isEnabled() && $this->isOriginMode();
    }

    /**
     * Pages requested by the warm-up cron per run (0 switches the warm-up off).
     *
     * @return int
     */
    public function getWarmupPagesPerMinute(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_WARMUP_PAGES_PER_MINUTE);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value)) {
            return self::DEFAULT_PAGES_PER_MINUTE;
        }

        return max(0, min(self::MAX_PAGES_PER_MINUTE, (int)$value));
    }

    /**
     * Whether a changed page is warmed again right away (default yes).
     *
     * @return bool
     */
    public function isRewarmOnChange(): bool
    {
        return $this->flagDefaultYes(self::XML_PATH_WARMUP_REWARM_ON_CHANGE);
    }

    /**
     * Whether the warm-up starts by itself after a full cache flush (default yes).
     *
     * @return bool
     */
    public function isAutoWarmAfterFlush(): bool
    {
        return $this->flagDefaultYes(self::XML_PATH_WARMUP_AUTO_AFTER_FLUSH);
    }

    /**
     * Optimized images and fonts are downloaded into pub/media/greenlight and referenced locally (default yes).
     *
     * @return bool
     */
    public function isLocalAssets(): bool
    {
        return $this->flagDefaultYes(self::XML_PATH_ASSETS_LOCAL);
    }

    /**
     * Local asset files not written or reused for this many days are deleted (default 30).
     *
     * @return int
     */
    public function getAssetsRetentionDays(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ASSETS_RETENTION_DAYS);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 1) {
            return self::DEFAULT_ASSETS_RETENTION_DAYS;
        }

        return min(self::MAX_ASSETS_RETENTION_DAYS, (int)$value);
    }

    /**
     * A full cache flush keeps the stored copies (served stale and refreshed) instead of deleting them (default yes).
     *
     * @return bool
     */
    public function isKeepOnFlush(): bool
    {
        return $this->flagDefaultYes(self::XML_PATH_ORIGIN_KEEP_ON_FLUSH);
    }

    /**
     * How long a stale copy is still served, in seconds (default 6 hours; 0 = never serve stale copies).
     *
     * @return int
     */
    public function getStaleMaxSeconds(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ORIGIN_STALE_MAX_HOURS);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 0) {
            return self::DEFAULT_STALE_MAX_HOURS * 3600;
        }

        return min(self::MAX_STALE_MAX_HOURS, (int)$value) * 3600;
    }

    /**
     * Age after which a stored copy counts as stale and is refreshed when the page is next viewed, in seconds
     * (default 7 days; 0 = no age limit, copies stay fresh until invalidated).
     *
     * @return int
     */
    public function getCopyLifetimeSeconds(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ORIGIN_COPY_LIFETIME_HOURS);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 0) {
            return self::DEFAULT_COPY_LIFETIME_HOURS * 3600;
        }

        return min(self::MAX_COPY_LIFETIME_HOURS, (int)$value) * 3600;
    }

    /**
     * Behind Varnish: age after which a stored copy counts as stale, in seconds, on top of the copy lifetime (the
     * smaller of the two applies, this one exactly, without the per-page share; default 20 h, below Magento's default
     * Varnish TTL of 24 h; 0 = off, only the copy lifetime). Behind Varnish the page generation cannot be read before
     * the render, so this bounds how long a copy made from an outdated render can live.
     *
     * @return int
     */
    public function getVarnishMaxCopyAgeSeconds(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ORIGIN_VARNISH_MAX_COPY_AGE_HOURS);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 0) {
            return self::DEFAULT_VARNISH_MAX_COPY_AGE_HOURS * 3600;
        }

        return min(self::MAX_COPY_LIFETIME_HOURS, (int)$value) * 3600;
    }

    /**
     * 0.9.4: most rows of the price index (and of the catalog rule prices of today) that a full price or catalog rule
     * reindex compares before and after (PriceSnapshot), so that only the pages of products whose price changed go
     * stale. A larger catalog gets the behaviour of before: every page with a product or category tag goes stale.
     * Default 500 000; 0 = never compare. No admin field (config:set).
     *
     * @return int
     */
    public function getPriceSnapshotMaxRows(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ORIGIN_PRICE_SNAPSHOT_MAX_ROWS);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 0) {
            return self::DEFAULT_PRICE_SNAPSHOT_MAX_ROWS;
        }

        return (int)$value;
    }

    /**
     * The client consents to field data (RUM): the script is switched on. Default NO since 0.8.0 (it was yes): the
     * client switches it on in this admin or in the Leggerio dashboard (ConsentSync keeps this value in step with the
     * service). See isRumActive() for whether it is rendered.
     *
     * @return bool
     */
    public function isRumEnabled(): bool
    {
        return (bool)(int)$this->scopeConfig->getValue(self::XML_PATH_RUM_ENABLED);
    }

    /**
     * Field data only after the visitor's analytics consent (0.8.4, default yes). Without DuoLabs_CookieConsent the
     * script then waits for the browser event "leggerio:consent" with detail.analytics true, or finds
     * window.leggerioConsent.analytics true (a consent banner of another vendor sets either); until then it writes
     * nothing (no gl_exp cookie, no sessionStorage gl_rum) and sends no beacon. No: the script starts at once, and
     * the shop is responsible for the visitors' consent. Unset counts as yes.
     *
     * @return bool
     */
    public function isRumWaitForConsent(): bool
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_RUM_WAIT_CONSENT);

        return $value === null || trim((string)$value) === '' || (bool)(int)$value;
    }

    /**
     * Check whether the client consents to lab measurements "before and after" on the service.
     *
     * Default no (0.8.0). When off, ApiClient::requestMeasurements() is not sent and the Page Speed report
     * explains where to switch them on.
     *
     * @return bool
     */
    public function isMeasureEnabled(): bool
    {
        return (bool)(int)$this->scopeConfig->getValue(self::XML_PATH_MEASURE_ENABLED);
    }

    /**
     * Whether the field data script is rendered (connector enabled, configured, field data on).
     *
     * The field data script is rendered: connector enabled, service URL and key set, rum_enabled on (the local copy of
     * the client's consent).
     *
     * @return bool
     */
    public function isRumActive(): bool
    {
        return $this->isEnabled() && $this->isConfigured() && $this->isRumEnabled();
    }

    /**
     * Percent of browser sessions that send beacons, 1 to 100 (default 100).
     *
     * @return int
     */
    public function getRumSample(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_RUM_SAMPLE);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value)) {
            return self::DEFAULT_RUM_SAMPLE;
        }

        return max(1, min(100, (int)$value));
    }

    /**
     * Split test on: switched on in the configuration (default no) and included in the site's plan (0.8.5). Without
     * the plan nobody is assigned to the holdout, no original is served for it, no order is counted per group: the
     * shop does not lose speed for a report the service would not make. Whether it can run on this setup is decided
     * by RequestVariant (Varnish needs the VCL snippet of 0.4.0).
     *
     * @return bool
     */
    public function isExperimentEnabled(): bool
    {
        return $this->isExperimentSwitchedOn() && $this->isExperimentInPlan();
    }

    /**
     * The admin switch alone (Split Test: Copies against Originals), whatever the plan.
     *
     * @return bool
     */
    public function isExperimentSwitchedOn(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_EXPERIMENT_ENABLED);
    }

    /**
     * The site's plan includes the split test, as the service last said (PlanFeatures). Unset: yes.
     *
     * @return bool
     */
    public function isExperimentInPlan(): bool
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_EXPERIMENT_IN_PLAN);

        return $value === null || $value === '' || (bool)(int)$value;
    }

    /**
     * Share of new visitors kept on the original pages, 1 to 50 (default 10).
     *
     * @return int
     */
    public function getHoldoutPercent(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_HOLDOUT_PERCENT);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value)) {
            return self::DEFAULT_HOLDOUT_PERCENT;
        }

        return max(1, min(self::MAX_HOLDOUT_PERCENT, (int)$value));
    }

    /**
     * Cookie names whose presence makes a request get the original page (comma, space or line separated).
     *
     * Names with other characters than letters, digits, "_", "." and "-" are ignored.
     *
     * @return string[]
     */
    public function getOffCookies(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::XML_PATH_ORIGIN_OFF_COOKIES);
        $names = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
            if (preg_match(self::COOKIE_NAME_PATTERN, $name) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return array_slice($names, 0, self::MAX_OFF_COOKIES);
    }

    /**
     * Query parameters that make a distinct page (lower case; comma, space or line separated). A visitor request
     * whose query has any other parameter (?x=1) is not recorded or submitted; marketing parameters (utm_*, gclid)
     * are removed first (NewPageGuard).
     * An empty value means the defaults; invalid names are ignored.
     *
     * @return string[]
     */
    public function getQueryParams(): array
    {
        $raw = strtolower((string)$this->scopeConfig->getValue(self::XML_PATH_ORIGIN_QUERY_PARAMS));
        $names = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
            if (preg_match(self::QUERY_PARAM_PATTERN, $name) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names === [] ? self::DEFAULT_QUERY_PARAMS : array_slice($names, 0, self::MAX_QUERY_PARAMS);
    }

    /**
     * New pages (rows never seen before) a store may record and submit per minute; default 60, 0 = no limit.
     *
     * @return int
     */
    public function getNewPagesPerMinute(): int
    {
        $value = $this->scopeConfig->getValue(self::XML_PATH_ORIGIN_NEW_PAGES_PER_MINUTE);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < 0) {
            return self::DEFAULT_NEW_PAGES_PER_MINUTE;
        }

        return min(self::MAX_NEW_PAGES_PER_MINUTE, (int)$value);
    }

    /**
     * New pages one client may record per minute and store view (0 = no per-client limit).
     *
     * New pages one client (visitor IP address, ClientAddress) may record per minute and store view, a share of
     * getNewPagesPerMinute(); default 10, 0 = no per-client limit. The warm-up is never limited.
     *
     * @return int
     */
    public function getNewPagesPerClient(): int
    {
        return $this->intValue(
            self::XML_PATH_ORIGIN_NEW_PAGES_PER_CLIENT,
            self::DEFAULT_NEW_PAGES_PER_CLIENT,
            0,
            self::MAX_NEW_PAGES_PER_MINUTE
        );
    }

    /**
     * Storefront paths without a URL rewrite that are pages of their own (CanonicalPath), relative to the store base
     * URL and compared exactly (case, trailing slash); a trailing "*" matches every path that starts with the rest.
     * One per line or comma separated; an empty value means the defaults, invalid entries are ignored.
     *
     * @return string[]
     */
    public function getPaths(): array
    {
        $raw = (string)$this->scopeConfig->getValue(self::XML_PATH_ORIGIN_PATHS);
        $paths = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $path) {
            $path = ltrim($path, '/');
            if (preg_match(self::PATH_PATTERN, $path) && !str_contains($path, '//') && !in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths === [] ? self::DEFAULT_PATHS : array_slice($paths, 0, self::MAX_PATHS);
    }

    /**
     * Age in days after which old page rows are removed by greenlight_pages_clean (PageCleaner); default 30.
     *
     * @return int
     */
    public function getCleanupDays(): int
    {
        return $this->intValue(
            self::XML_PATH_ORIGIN_CLEANUP_DAYS,
            self::DEFAULT_CLEANUP_DAYS,
            1,
            self::MAX_CLEANUP_DAYS
        );
    }

    /**
     * Page rows greenlight_pages_clean removes at most per run; default 1000, 0 = no cleanup.
     *
     * @return int
     */
    public function getCleanupRows(): int
    {
        return $this->intValue(
            self::XML_PATH_ORIGIN_CLEANUP_ROWS,
            self::DEFAULT_CLEANUP_ROWS,
            0,
            self::MAX_CLEANUP_ROWS
        );
    }

    /**
     * Page entries with a query one path may have (0 = no cap).
     *
     * Page entries with a query (?p=2, ?color=4) one path may have (NewPageGuard / PageSubmitter: variant-limit);
     * default 30, 0 = no cap.
     *
     * @return int
     */
    public function getVariantsPerPath(): int
    {
        return $this->intValue(
            self::XML_PATH_ORIGIN_VARIANTS_PER_PATH,
            self::DEFAULT_VARIANTS_PER_PATH,
            0,
            self::MAX_VARIANTS_PER_PATH
        );
    }

    /**
     * Whole number setting: empty, non-numeric or below $min gives $default; above $max gives $max.
     *
     * @param string $path
     * @param int $default
     * @param int $min
     * @param int $max
     * @return int
     */
    private function intValue(string $path, int $default, int $min, int $max): int
    {
        $value = $this->scopeConfig->getValue($path);
        if ($value === null || trim((string)$value) === '' || !is_numeric($value) || (int)$value < $min) {
            return $default;
        }

        return min($max, (int)$value);
    }

    /**
     * The settings that change the HTML sent to the service or the copy stored from its answer ("delivery
     * configuration fingerprint"): the service URL (RUM beacon endpoint in every page,
     * service asset URLs in the copies), the field data script and split test attributes rendered into the page
     * (Block\Rum: data-gl-endpoint, data-gl-sample, data-gl-holdout), and local assets (copies point at
     * pub/media/greenlight or at the service). Settings without effect are left out (sample and split test while the
     * script is off, holdout while the split test is off, sample while every request renders data-gl-sample="100":
     * see isSampleOverriddenBySplitTest()), so changing them costs no re-optimization.
     *
     * Not part of it: the source hash (a contract with the service, computed from the HTML alone), the static
     * content version and the copy format (CopyStore checks them on their own), enabled / delivery / API key (no
     * copy is served or stored while they are off; switching on again keeps copies of the same settings).
     *
     * @return array<string, bool|int|string|null>
     */
    public function getDeliveryFingerprintInputs(): array
    {
        $rum = $this->isRumEnabled();
        $experiment = $rum && $this->isExperimentEnabled();

        // Only when set: a shop that never touches it keeps its fingerprint. Switching it on resends the pages without
        // "csp" (the policy is not known any more), so copies made under a known policy are replaced.
        $cspExternal = $this->isCspExternal() ? ['csp_external' => true] : [];
        // 0.9.0, only when on (shops that never switch it keep their fingerprint): copies made with font subsets
        // served from the service must not outlive switching it off, and the other way round.
        $cspExternal += $this->isFontSubsetAllowed() ? ['font_subset' => true] : [];
        // Settings of Magento_Csp (mode, report URI, whitelists): they decide the policy of every page. Left out when
        // the module is not there or has no settings.
        $magentoCsp = $this->magentoCspSettingsHash();
        $cspExternal += $magentoCsp !== null ? ['magento_csp' => $magentoCsp] : [];
        // DuoLabs_CookieConsent adds its banner and head script to every page and may make the field data tag wait
        // for consent (Block\Rum via ConsentGate): copies made before it was switched on would have neither. Only
        // when on, so shops without the consent module keep their fingerprint.
        // Deliberately not the exact rules of ConsentGate (store scope + Module\Manager): the fingerprint is one value
        // for the whole delivery and, like every greenlight/* input above, is read at the default scope; asking the
        // module manager would add a dependency to this settings class. The difference is harmless: a module that is
        // disabled with its settings left on only costs one extra resend, and a shop that switches consent on for
        // a single store view (not at the default scope) must flush the copies itself (docs of the consent module).
        if ($this->scopeConfig->isSetFlag(ConsentGate::XML_PATH_ENABLED)) {
            $cspExternal['cookie_consent'] = $rum && $this->scopeConfig->isSetFlag(ConsentGate::XML_PATH_INTEGRATION)
                ? ConsentGate::CATEGORY
                : true;
        }

        return $cspExternal + [
            'v' => 1,
            'service_url' => $this->getServiceUrl(),
            'rum_enabled' => $rum,
        ] + ($rum && !($this->scopeConfig->isSetFlag(ConsentGate::XML_PATH_ENABLED)
                && $this->scopeConfig->isSetFlag(ConsentGate::XML_PATH_INTEGRATION))
            // Only while the tag can carry data-gl-wait: with the consent module on and its integration on it never
            // does (the integration defaults to 1 even while the module is off).
            ? ['rum_wait' => $this->isRumWaitForConsent()]
            : []) + [
            'rum_sample' => $rum && !$this->isSampleOverriddenBySplitTest() && !$this->isSampleAlways100()
                ? $this->getRumSample()
                : null,
            'experiment_enabled' => $experiment,
            'holdout_percent' => $experiment ? $this->getHoldoutPercent() : null,
            'assets_local' => $this->isLocalAssets(),
        ];
    }

    /**
     * Hash of Magento's CSP settings (keys sorted), or null when there are none.
     *
     * @return string|null SHA-256 of the "csp" settings tree of Magento (null: none)
     */
    private function magentoCspSettingsHash(): ?string
    {
        $settings = $this->scopeConfig->getValue('csp');
        if (!is_array($settings) || $settings === []) {
            return null;
        }
        $sort = static function (array $tree) use (&$sort): array {
            ksort($tree);
            foreach ($tree as $key => $value) {
                if (is_array($value)) {
                    $tree[$key] = $sort($value);
                }
            }

            return $tree;
        };

        return hash('sha256', (string)json_encode($sort($settings), JSON_UNESCAPED_SLASHES));
    }

    /**
     * Every rendered field data script carries data-gl-sample="100", whatever the configured sample. Mirrors
     * Block\Rum::getAttributes(): the sample is replaced exactly while Block\Rum::isExperimentRunning(), i.e. split
     * test on, origin delivery active and, behind Varnish, the request carries X-GL-Variant (VCL snippet of 0.4.0).
     * The last condition is per request and cannot be known here: behind Varnish (page cache application set to
     * Varnish) the configured sample can still be rendered, so it counts. Built-in cache: it never is.
     *
     * @return bool
     */
    public function isSampleOverriddenBySplitTest(): bool
    {
        return $this->isExperimentEnabled()
            && $this->isOriginActive()
            && (int)$this->scopeConfig->getValue(self::XML_PATH_CACHING_APPLICATION) !== self::CACHING_VARNISH;
    }

    /**
     * Split test on (origin delivery active) behind Varnish with the configured sample 100: a request with
     * X-GL-Variant renders the split test's 100, one without renders the configured 100, so the HTML is the same
     * either way and the sample is left out of the fingerprint as with the built-in cache (no needless refresh when
     * the page cache application changes).
     *
     * @return bool
     */
    private function isSampleAlways100(): bool
    {
        return $this->isExperimentEnabled() && $this->isOriginActive() && $this->getRumSample() === 100;
    }

    /**
     * SHA-256 (hex) of getDeliveryFingerprintInputs(): stored with every submission (greenlight_page) and copy
     * (greenlight_copy); a copy of another fingerprint is never served (CopyStore::evaluate()).
     *
     * @return string
     */
    public function getDeliveryFingerprint(): string
    {
        return hash('sha256', (string)json_encode($this->getDeliveryFingerprintInputs(), JSON_UNESCAPED_SLASHES));
    }

    /**
     * Whether the service may store subsets of the shop's own fonts and serve them from its host (0.9.0, owner's
     * decision 19.12.2026: off unless the shop owner switches it on, because of font licences). Sent with every
     * optimize as "fontSubset".
     *
     * @return bool
     */
    public function isFontSubsetAllowed(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ASSETS_FONT_SUBSET);
    }

    /**
     * Read a yes/no setting whose unset value means yes.
     *
     * @param string $path
     * @return bool
     */
    private function flagDefaultYes(string $path): bool
    {
        $value = $this->scopeConfig->getValue($path);

        return $value === null || $value === '' ? true : (bool)(int)$value;
    }

    /**
     * HTTP Basic credentials for the module's own requests to this shop (warm-up, sitemap, greenlight:submit).
     *
     * Needed only when the shop itself is password-protected, e.g. a staging server.
     *
     * @return array{0: string, 1: string}|null
     */
    public function getOwnHttpAuth(): ?array
    {
        $user = trim((string)$this->scopeConfig->getValue(self::XML_PATH_WARMUP_HTTP_USER));
        $encrypted = (string)$this->scopeConfig->getValue(self::XML_PATH_WARMUP_HTTP_PASSWORD);
        if ($user === '' || $encrypted === '') {
            return null;
        }

        return [$user, (string)$this->encryptor->decrypt($encrypted)];
    }

    /**
     * Whether the module's own requests to this shop try the local web server first (0.9.0, default yes).
     *
     * @return bool
     */
    public function isWarmupLocalRoute(): bool
    {
        return $this->flagDefaultYes(self::XML_PATH_WARMUP_LOCAL_ROUTE);
    }

    /**
     * Configured address of the local web server: [host, port|null], or null when not set or not valid.
     *
     * Host: an IPv4 address, a bracketed IPv6 address or a host name (Docker service); port 1-65535.
     *
     * @return array{0: string, 1: int|null}|null
     */
    public function getWarmupOriginAddress(): ?array
    {
        return self::parseOriginAddress((string)$this->scopeConfig->getValue(self::XML_PATH_WARMUP_ORIGIN_ADDRESS));
    }

    /**
     * Parse "host" / "host:port" / "[v6]" / "[v6]:port"; null when empty or not valid.
     *
     * @param string $value
     * @return array{0: string, 1: int|null}|null
     */
    public static function parseOriginAddress( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $value
    ): ?array {
        $value = strtolower(trim($value));
        if ($value === '' || strlen($value) > 255) {
            return null;
        }
        if (preg_match('/^(\[[0-9a-f:.]+\])(?::(\d{1,5}))?$/D', $value, $m) === 1) {
            $host = $m[1];
            if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }
        } elseif (preg_match('/^([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::(\d{1,5}))?$/D', $value, $m) === 1) {
            $host = $m[1];
        } else {
            return null;
        }
        $port = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        return [$host, $port];
    }
}
