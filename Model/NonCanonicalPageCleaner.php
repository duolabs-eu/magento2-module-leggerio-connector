<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * 0.8.1, part of cron greenlight_pages_clean (after PageCleaner): removes page rows whose URL does not pass the
 * CURRENT canonical-path rule (CanonicalPath, with the configured paths greenlight/origin/paths), whatever their age
 * or state. Such a row can never be submitted (PageSubmitter answers path-ignored); rows recorded before the rule
 * (0.4.3) or by greenlight:submit (which skips it) stayed, and behind Varnish the warm-up requested them every minute.
 * The rule may change with the configuration, so this runs on every cleanup, not once as a data patch.
 *
 * The rule applied to a stored URL (the request itself is not available): the URL without query and fragment must
 * start with a base link URL (secure or unsecure, store code included when Magento adds it) of the row's store view;
 * the rest is the path, classified by CanonicalPath::classifyStoredPath() (the same code as a request: "//" and a
 * leading "/" are not canonical, one leading "index.php/" is dropped, home page and configured paths are canonical);
 * any other path is canonical when it is exactly (CanonicalPath::isSpellingOf()) the request path of a URL rewrite of
 * that store view that is not a redirect.
 * Kept, as unknown: sitemap placeholders (url_<sha1>; the warm-up removes or replaces them, and the sitemap would add
 * them back), rows without a store view, rows whose URL is under no base URL of their store view (another host is
 * the foreign host pass of PageCleaner; a {{base_url}} placeholder in cron gives no usable base URL), and the whole
 * window when the rewrite lookup fails. A "submitted" row within the in-flight window is never removed.
 *
 * Bounded like PageCleaner's foreign host pass: at most the scan window of rows per run, walking the primary key after
 * a cursor kept in the Magento cache; one rewrite query per store view and chunk of paths; at most
 * Config::getCleanupRows() rows removed per run. The DELETE repeats the refs and URLs read. Copies and tags go with the
 * row (foreign keys), the fast layer by PageStore::remove(). One notice per run with the count per URL host.
 */
class NonCanonicalPageCleaner
{
    public const SCAN_WINDOW = 5000;
    public const CURSOR_KEY = 'greenlight_pages_clean_cursor_non_canonical';
    private const CURSOR_LIFETIME = 86400;
    private const CHUNK = 500;

    /** @var array<int, string[]|null> Base link URLs per store view read in this run */
    private array $bases = [];

    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param CanonicalPath $canonicalPath The canonical-path rule (classifyStoredPath())
     * @param StoreManagerInterface $storeManager Base URLs of the store views
     * @param Clock $clock
     * @param CacheInterface $cache Scan cursor
     * @param PageStore $pageStore Fast layer of the copies of removed rows
     * @param LoggerInterface $logger
     * @param int $scanWindow Rows read per run (tests pass a small one)
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly CanonicalPath $canonicalPath,
        private readonly StoreManagerInterface $storeManager,
        private readonly Clock $clock,
        private readonly CacheInterface $cache,
        private readonly PageStore $pageStore,
        private readonly LoggerInterface $logger,
        private readonly int $scanWindow = self::SCAN_WINDOW
    ) {
    }

    /**
     * Remove page rows whose URL is not canonical, one window of the table per run.
     *
     * @return int Rows removed
     */
    public function clean(): int
    {
        $limit = $this->config->getCleanupRows();
        if ($limit <= 0) {
            return 0;
        }
        $this->bases = [];
        $connection = $this->resource->getConnection();
        $pages = $this->resource->getTableName(PageRepository::TABLE);
        $cursor = $this->loadCursor();
        $select = $connection->select()
            ->from($pages, ['ref', 'url', 'store_id'])
            ->order('ref ASC')
            ->limit($this->scanWindow);
        if ($cursor !== null) {
            $select->where('ref > ?', $cursor);
        }
        $window = $connection->fetchAll($select);

        try {
            $found = $this->nonCanonical($window);
        } catch (\Throwable $e) {
            // The window is read again next run; nothing is removed on an unknown answer.
            $this->logger->warning(
                'Leggerio: non-canonical page cleanup: URL rewrite lookup failed: ' . $e->getMessage()
            );

            return 0;
        }
        $last = $window === [] ? null : (string)$window[count($window) - 1]['ref'];
        if (count($found) > $limit) {
            $found = array_slice($found, 0, $limit, true);
            // Continue after the last row removed: the rows after it in this window are read again next run.
            $last = (string)array_key_last($found);
        } elseif (count($window) < $this->scanWindow) {
            $last = null;
        }
        $removed = $this->remove($found, $pages);
        $this->saveCursor($last);

        if ($removed !== []) {
            $perHost = [];
            foreach ($removed as $url) {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction -- splits the string only, no request
                $host = strtolower((string)parse_url($url, PHP_URL_HOST));
                $perHost[$host] = ($perHost[$host] ?? 0) + 1;
            }
            ksort($perHost);
            $this->logger->notice(sprintf(
                'Leggerio: removed %d page entr%s that are not canonical storefront URLs (%s; greenlight_pages_clean).',
                count($removed),
                count($removed) === 1 ? 'y' : 'ies',
                implode(', ', array_map(
                    static fn (string $host, int $count): string => $host . ': ' . $count,
                    array_keys($perHost),
                    $perHost
                ))
            ));
        }

        return count($removed);
    }

    /**
     * Rows of the window that are not canonical, in the window's (ref) order.
     *
     * @param array<int,array<string,mixed>> $window
     * @return array<string, string> ref => url
     */
    private function nonCanonical(array $window): array
    {
        $verdict = [];
        $lookup = [];
        foreach ($window as $row) {
            $ref = (string)$row['ref'];
            if (str_starts_with($ref, PageRepository::PLACEHOLDER_PREFIX) || $row['store_id'] === null) {
                continue;
            }
            $storeId = (int)$row['store_id'];
            $path = $this->pathOf((string)$row['url'], $storeId);
            if ($path === null) {
                continue;
            }
            [$class, $path] = $this->canonicalPath->classifyStoredPath($path);
            if ($class === CanonicalPath::NOT_CANONICAL) {
                $verdict[$ref] = false;
            } elseif ($class === null) {
                $lookup[$storeId][$ref] = $path;
            }
        }
        foreach ($lookup as $storeId => $paths) {
            foreach (array_chunk($paths, self::CHUNK, true) as $chunk) {
                $rewrites = $this->rewritePaths($storeId, $chunk);
                foreach ($chunk as $ref => $path) {
                    $verdict[$ref] = $this->matchesRewrite($path, $rewrites);
                }
            }
        }
        $found = [];
        foreach ($window as $row) {
            $ref = (string)$row['ref'];
            if (($verdict[$ref] ?? true) === false) {
                $found[$ref] = (string)$row['url'];
            }
        }

        return $found;
    }

    /**
     * Whether the path is the exact spelling of one of the rewrite request paths.
     *
     * @param string $path
     * @param string[] $rewrites
     * @return bool
     */
    private function matchesRewrite(string $path, array $rewrites): bool
    {
        foreach ($rewrites as $requestPath) {
            if (CanonicalPath::isSpellingOf($path, $requestPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Request paths of the store view's non-redirect URL rewrites among the given paths.
     *
     * Request paths of the store view's URL rewrites that are not redirects, among the paths and their URL-decoded
     * forms (MySQL compares case-insensitively; the exact comparison is matchesRewrite()).
     *
     * @param int $storeId
     * @param array<string,string> $paths
     * @return string[]
     */
    private function rewritePaths(int $storeId, array $paths): array
    {
        $candidates = [];
        foreach ($paths as $path) {
            $candidates[$path] = true;
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes a URL path string for comparison, no request
            $candidates[rawurldecode($path)] = true;
        }
        $connection = $this->resource->getConnection();

        return array_map('strval', $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('url_rewrite'), ['request_path'])
                ->where('store_id = ?', $storeId)
                ->where('redirect_type = ?', 0)
                ->where('request_path IN (?)', array_map('strval', array_keys($candidates)))
        ));
    }

    /**
     * The path of the URL below a base link URL of the store view (no query, no fragment); null when it is under none.
     *
     * @param string $url
     * @param int $storeId
     * @return string|null
     */
    private function pathOf(string $url, int $storeId): ?string
    {
        $url = explode('?', explode('#', trim($url), 2)[0], 2)[0];
        foreach ($this->baseUrls($storeId) ?? [] as $base) {
            if (strlen($url) >= strlen($base) && strcasecmp(substr($url, 0, strlen($base)), $base) === 0) {
                return substr($url, strlen($base));
            }
            if (strcasecmp($url . '/', $base) === 0) {
                return '';
            }
        }

        return null;
    }

    /**
     * Base URLs of a store view (secure and not), or null when the store cannot be read.
     *
     * @param int $storeId
     * @return string[]|null Secure and unsecure base link URLs, each ending with "/"; null: not readable
     */
    private function baseUrls(int $storeId): ?array
    {
        if (array_key_exists($storeId, $this->bases)) {
            return $this->bases[$storeId];
        }
        try {
            $store = $this->storeManager->getStore($storeId);
            $bases = [];
            foreach ([true, false] as $secure) {
                $base = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure);
                if (preg_match('#^https?://[^/{}]+/#i', $base . (str_ends_with($base, '/') ? '' : '/')) === 1) {
                    $bases[] = rtrim($base, '/') . '/';
                }
            }
            $bases = array_values(array_unique($bases));
        } catch (\Throwable) {
            $bases = null;
        }

        return $this->bases[$storeId] = ($bases === [] ? null : $bases);
    }

    /**
     * Delete the rows (refs and URLs as read; never a "submitted" row in flight) and the fast layer of their copies.
     *
     * @param array<string,string> $found ref => url
     * @param string $pages
     * @return array<string, string> ref => url of the rows removed
     */
    private function remove(array $found, string $pages): array
    {
        if ($found === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $copies = $this->resource->getTableName('greenlight_copy');
        $inFlight = gmdate('Y-m-d H:i:s', $this->clock->now() - PageSubmitter::IN_FLIGHT_WINDOW);
        $removed = [];
        foreach (array_chunk($found, self::CHUNK, true) as $chunk) {
            $refs = array_map('strval', array_keys($chunk));
            $withCopy = array_map('strval', $connection->fetchCol(
                $connection->select()->distinct()->from($copies, ['ref'])->where('ref IN (?)', $refs)
            ));
            $connection->delete($pages, [
                'ref IN (?)' => $refs,
                'url IN (?)' => array_values(array_unique($chunk)),
                sprintf(
                    "NOT (state = '%s' AND COALESCE(submitted_at, updated_at) >= '%s')",
                    PageRepository::STATE_SUBMITTED,
                    $inFlight
                ),
            ]);
            $left = array_flip(array_map('strval', $connection->fetchCol(
                $connection->select()->from($pages, ['ref'])->where('ref IN (?)', $refs)
            )));
            foreach ($chunk as $ref => $url) {
                if (!isset($left[(string)$ref])) {
                    $removed[(string)$ref] = $url;
                }
            }
            foreach ($withCopy as $ref) {
                if (isset($removed[$ref])) {
                    $this->forgetFast($ref);
                }
            }
        }

        return $removed;
    }

    /**
     * Remove the fast-layer entries of a page for every device.
     *
     * @param string $ref
     * @return void
     */
    private function forgetFast(string $ref): void
    {
        foreach (DeviceDetector::DEVICES as $device) {
            try {
                $this->pageStore->remove($ref, $device);
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: cannot remove a cached copy: ' . $e->getMessage());
            }
        }
    }

    /**
     * Ref where the last run stopped, or null to start at the beginning.
     *
     * @return string|null Last ref looked at
     */
    private function loadCursor(): ?string
    {
        try {
            $raw = $this->cache->load(self::CURSOR_KEY);
        } catch (\Throwable) {
            return null;
        }

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * Remember where the next run starts (null: at the beginning).
     *
     * @param string|null $ref Null: start over next run
     * @return void
     */
    private function saveCursor(?string $ref): void
    {
        try {
            if ($ref === null) {
                $this->cache->remove(self::CURSOR_KEY);
            } else {
                $this->cache->save($ref, self::CURSOR_KEY, [], self::CURSOR_LIFETIME);
            }
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- cursor is optional
            // Without a cursor the next run starts at the beginning.
        }
    }
}
