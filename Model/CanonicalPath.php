<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\UrlInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Psr\Log\LoggerInterface;

/**
 * Only a request for a canonical storefront URL may create a page row and an
 * optimization job. Magento answers many spellings of one page with 200, and every spelling is a page cache entry
 * and a page row of its own: /catalog/category/view/id/5/x/1, /cms/index/index/foo/bar (any key/value pairs after a
 * standard route), /Product.html, /produ%63t.html (the rewrite lookup is case-insensitive in MySQL and also tries the
 * URL-decoded path), //product.html (Magento drops repeated leading slashes), /c.html?&&p=2.
 *
 * Accepted (checked against the request in which the module runs, so the rule is the same in every hook point):
 * 1. The raw request path (REQUEST_URI) has no "//" and ends with the path info Magento routed (no other rewriting
 *    of the path), and its query, if any, is non-empty, has no empty pair and no parameter twice (a "[]" filter
 *    excepted).
 * 2. The path info (relative to the store base URL, store code removed) is
 *    - empty: the home page;
 *    - exactly the request path of a URL rewrite of the store that is not a redirect. A rendered request routed by
 *      Magento's rewrite router carries that request path as the alias "rewrite_request_path", taken from the
 *      url_rewrite row, so the comparison costs nothing; a page cache hit is never routed, and a routed request
 *      without the alias is checked with one lookup (UrlFinderInterface, the router's own); or
 *    - in the configured list of paths without a rewrite (Config::getPaths(): search results, contact form).
 * Everything is compared byte for byte (case, encoding, trailing slash), so a variant Magento would also answer never
 * matches; only a request path with non-ASCII characters is also accepted in the percent-encoded form a browser sends
 * (isSpellingOf()). A rejected request gets the page as rendered and creates nothing (PageSubmitter: path-ignored).
 *
 * A failed rewrite lookup (database error) or an unknown store view is not an answer: classify() returns UNKNOWN,
 * PageSubmitter answers path-unknown and the warm-up keeps the row for the next run. A path found to be no rewrite
 * is remembered in the Magento cache for NEGATIVE_LIFETIME (one hour), so a page cache hit of such a page does not
 * query url_rewrite on every request; a rewrite created meanwhile is recognised after at most that hour.
 *
 * Sitemap URLs (Magento's sitemap lists the rewrite request paths and the store base URL) pass; so do the warm-up
 * requests of rows recorded by visitors under this rule. index.php in front of the path (/index.php/product.html)
 * is not checked: it gives at most one more spelling per page.
 */
class CanonicalPath
{
    public const CANONICAL = 'canonical';
    public const NOT_CANONICAL = 'not-canonical';
    /** The rewrite lookup failed: neither answer is known. */
    public const UNKNOWN = 'unknown';
    /** Negative cache entry of isRewrite() (seconds). */
    public const NEGATIVE_LIFETIME = 3600;
    private const NEGATIVE_KEY_PREFIX = 'greenlight_no_rewrite_';

    /**
     * @param HttpRequest $request
     * @param UrlFinderInterface $urlFinder
     * @param Config $config
     * @param LoggerInterface $logger
     * @param CacheInterface $cache
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly UrlFinderInterface $urlFinder,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * Whether the current request asks for a canonical URL of the store view.
     *
     * Whether the current request asks for a canonical URL of the store view (see the class comment); a failed
     * lookup counts as "no".
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isCanonicalRequest(?int $storeId): bool
    {
        return $this->classify($storeId) === self::CANONICAL;
    }

    /**
     * Classify the current request as CANONICAL, NOT_CANONICAL or UNKNOWN (see the class comment).
     *
     * @param int|null $storeId
     * @return string CANONICAL, NOT_CANONICAL or UNKNOWN (the rewrite lookup failed)
     */
    public function classify(?int $storeId): string
    {
        try {
            $requestUri = (string)$this->request->getRequestUri();
            $pathInfo = (string)$this->request->getOriginalPathInfo();
            $alias = $this->request->getAlias(UrlInterface::REWRITE_REQUEST_PATH_ALIAS);
        } catch (\Throwable) {
            return self::NOT_CANONICAL;
        }
        if (!self::isCleanRequestUri($requestUri, $pathInfo)) {
            return self::NOT_CANONICAL;
        }
        $path = ltrim($pathInfo, '/');
        if ($path === '') {
            return self::CANONICAL;
        }
        if (is_string($alias) && $alias !== '') {
            // Routed by the rewrite router: the alias is the request path stored in url_rewrite.
            return self::isSpellingOf($path, $alias) ? self::CANONICAL : self::NOT_CANONICAL;
        }
        if ($this->classifyWithoutRewrite($path) === self::CANONICAL) {
            return self::CANONICAL;
        }
        if ($storeId === null) {
            // No store view to look the rewrite up in: no answer, like a failed lookup.
            return self::UNKNOWN;
        }

        return $this->isRewrite($path, $storeId);
    }

    /**
     * Classify a path that is not routed without the rewrite lookup (null: the lookup decides).
     *
     * Rule 2 of the class comment for a path that is not routed (no rewrite alias), without the rewrite lookup: the
     * home page and the configured paths are canonical; anything else is for the rewrite lookup to decide (null).
     *
     * @param string $path Path info without the leading slash
     * @return string|null CANONICAL, or null: only a URL rewrite makes it canonical
     */
    public function classifyWithoutRewrite(string $path): ?string
    {
        return $path === '' || $this->isListedPath($path) ? self::CANONICAL : null;
    }

    /**
     * The same rule for a URL stored in greenlight_page (NonCanonicalPageCleaner, 0.8.1): $path is the part of the URL
     * below the store view's base link URL, without query and fragment, as Magento would derive the path info from
     * it. Rule 1 as far as a stored URL allows ("//" in the path); one leading "index.php/" is dropped as Magento's
     * request does (the class comment: /index.php/product.html is the same page and is accepted); then
     * classifyWithoutRewrite(). The rewrite part is the caller's, compared with isSpellingOf().
     *
     * @param string $path
     * @return array{0: string|null, 1: string} [CANONICAL / NOT_CANONICAL / null (rewrite decides), path info]
     */
    public function classifyStoredPath(string $path): array
    {
        if (str_starts_with($path, '/') || str_contains($path, '//')) {
            return [self::NOT_CANONICAL, $path];
        }
        if ($path === 'index.php') {
            $path = '';
        } elseif (str_starts_with($path, 'index.php/')) {
            $path = substr($path, strlen('index.php/'));
            if (str_starts_with($path, '/')) {
                return [self::NOT_CANONICAL, $path];
            }
        }

        return [$this->classifyWithoutRewrite($path), $path];
    }

    /**
     * Rule 1 of the class comment.
     *
     * @param string $requestUri Raw request URI (path and query; an absolute URI is accepted too)
     * @param string $pathInfo Path info Magento derived from it
     * @return bool
     */
    public static function isCleanRequestUri( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $requestUri,
        string $pathInfo
    ): bool {
        $hash = strpos($requestUri, '#');
        if ($hash !== false) {
            $requestUri = substr($requestUri, 0, $hash);
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*://[^/?]*#i', $requestUri, $match) === 1) {
            // Absolute form (a request through a forward proxy): only path and query count.
            $requestUri = substr($requestUri, strlen($match[0]));
        }
        $query = null;
        $mark = strpos($requestUri, '?');
        if ($mark !== false) {
            $query = substr($requestUri, $mark + 1);
            $requestUri = substr($requestUri, 0, $mark);
        }
        if (str_contains($requestUri, '//')) {
            return false;
        }
        if (ltrim($pathInfo, '/') !== '' && !str_ends_with($requestUri, $pathInfo)) {
            return false;
        }

        return $query === null || self::isCleanQuery($query);
    }

    /**
     * A query is clean when it is not empty, has no empty pair (?&p=2, ?p=2&&) and names no parameter twice
     * (?p=2&p=3), except array parameters written exactly name[] (color[]=1&color[]=2; the only form the
     * allow-list accepts, NewPageGuard::parameterName()).
     *
     * @param string $query Without the "?"
     * @return bool
     */
    public static function isCleanQuery( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $query
    ): bool {
        if ($query === '') {
            return false;
        }
        $names = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                return false;
            }
            $name = explode('=', $pair, 2)[0];
            if ($name === '') {
                return false;
            }
            if (str_ends_with($name, '[]')) {
                continue;
            }
            if (isset($names[$name])) {
                return false;
            }
            $names[$name] = true;
        }

        return true;
    }

    /**
     * Whether the path is in the configured list of paths without a rewrite ("*" at the end: prefix).
     *
     * @param string $path Path info without the leading slash
     * @return bool
     */
    public function isListedPath(string $path): bool
    {
        foreach ($this->config->getPaths() as $listed) {
            if (str_ends_with($listed, '*')) {
                if (str_starts_with($path, substr($listed, 0, -1))) {
                    return true;
                }
            } elseif ($path === $listed) {
                return true;
            }
        }

        return false;
    }

    /**
     * The path is exactly the request path of a URL rewrite of the store that is not a redirect. The finder also
     * matches other case, the URL-decoded path and the path with or without a trailing slash (and then answers with
     * a redirect to the stored path), hence the exact comparison.
     *
     * A "no" is cached for NEGATIVE_LIFETIME; a failed lookup is UNKNOWN and not cached.
     *
     * @param string $path
     * @param int $storeId
     * @return string CANONICAL, NOT_CANONICAL or UNKNOWN
     */
    private function isRewrite(string $path, int $storeId): string
    {
        $key = self::NEGATIVE_KEY_PREFIX . $storeId . '_' . sha1($path);
        try {
            if ($this->cache->load($key) !== false) {
                return self::NOT_CANONICAL;
            }
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- falls back to lookup
            // Cache unavailable: look the path up.
        }
        try {
            $rewrite = $this->urlFinder->findOneByData([
                UrlRewrite::REQUEST_PATH => $path,
                UrlRewrite::STORE_ID => $storeId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: URL rewrite lookup failed: ' . $e->getMessage());

            return self::UNKNOWN;
        }
        if ($rewrite !== null
            && self::isSpellingOf($path, (string)$rewrite->getRequestPath())
            && (int)$rewrite->getRedirectType() === 0
        ) {
            return self::CANONICAL;
        }
        try {
            $this->cache->save('1', $key, [], self::NEGATIVE_LIFETIME);
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- cache write is optional
            // Not cached: the next hit looks it up again.
        }

        return self::NOT_CANONICAL;
    }

    /**
     * The raw request path is the stored rewrite request path itself, or, for a request path with characters a
     * browser must percent-encode (a non-ASCII URL key), its encoded form as a browser sends it (each segment
     * rawurlencode()d, upper-case hex). Any other spelling (other case, %63 for "c", trailing slash) is not.
     *
     * @param string $path Raw path info without the leading slash
     * @param string $requestPath Request path of the url_rewrite row
     * @return bool
     */
    public static function isSpellingOf( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $path,
        string $requestPath
    ): bool {
        if ($requestPath === '') {
            return false;
        }
        if ($path === $requestPath) {
            return true;
        }

        return $path === implode('/', array_map('rawurlencode', explode('/', $requestPath)));
    }
}
