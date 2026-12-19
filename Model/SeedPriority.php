<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Page types of freshly seeded URLs, so that the first warm-up run starts with the pages a shop owner looks at first
 * (0.8.11, owner's decision 19.12.2026).
 *
 * A placeholder row from the sitemap has no page type until the page is rendered, and the warm-up orders by page
 * type (PageRepository::WARM_ORDER: home, categories, CMS pages, products, then unknown). Without a type the first
 * batch is any ten sitemap URLs. Here, before the rows are written:
 * - the base URL of each active store view is the home page;
 * - the first category URL and the first product URL (in seed order) are found in `url_rewrite` (no redirect) and
 *   typed as such. Only one of each: the rest keeps no type and is warmed in the usual order, so a large catalogue
 *   is not reordered.
 * Any failure (no table, no store) types nothing more than the home pages: seeding never fails because of it.
 */
class SeedPriority
{
    public const TYPE_HOME = 'home';
    public const TYPE_CATEGORY = 'category';
    public const TYPE_PRODUCT = 'product';
    /** URLs looked up in url_rewrite at most (in seed order), and per query. */
    public const MAX_LOOKUP = 2000;
    private const CHUNK = 500;

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Home page URLs of the active store views: base link URL => store id. Unsecure base, as WarmupTargets; the
     * sitemap seed switches it to the scheme the sitemap uses for that host (WarmupQueue).
     *
     * @return array<string,int>
     */
    public function homeUrls(): array
    {
        $homes = [];
        foreach ($this->stores() as [$storeId, $bases]) {
            $homes[$bases[0]] = $storeId;
        }

        return $homes;
    }

    /**
     * Page types to store with the seeded rows: url => home / category / product; URLs not listed stay untyped.
     *
     * Matching ignores the scheme (secure and unsecure base URLs of each store view). URLs with a query are never
     * typed: such rows are warmed only after a visitor saw them, and must not jump the queue.
     *
     * @param string[] $urls In seed order
     * @return array<string,string>
     */
    public function types(array $urls): array
    {
        $bases = [];
        foreach ($this->stores() as [$storeId, $storeBases]) {
            foreach ($storeBases as $base) {
                $bases[self::schemeless(rtrim($base, '/'))][$storeId] = $storeId;
            }
        }
        $types = [];
        $candidates = [];
        foreach ($urls as $url) {
            $url = (string)$url;
            if (str_contains($url, '?') || str_contains($url, '#')) {
                continue;
            }
            $match = $this->matchBase($url, $bases);
            if ($match === null) {
                continue;
            }
            [$storeIds, $path] = $match;
            if ($path === '') {
                $types[$url] = self::TYPE_HOME;
            } elseif (count($candidates) < self::MAX_LOOKUP) {
                $candidates[] = [$url, $storeIds, $path];
            }
        }
        if ($candidates === []) {
            return $types;
        }
        $paths = [];
        foreach ($candidates as [, , $path]) {
            $paths[$path] = true;
            $paths[$path . '/'] = true;
        }
        try {
            $rewrites = $this->rewriteTypes(array_map('strval', array_keys($paths)));
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read url_rewrite for the warm-up order: ' . $e->getMessage());

            return $types;
        }
        $found = [];
        foreach ($candidates as [$url, $storeIds, $path]) {
            $type = null;
            foreach ($storeIds as $storeId) {
                $type ??= $rewrites[$storeId . '|' . $path] ?? $rewrites[$storeId . '|' . $path . '/'] ?? null;
            }
            if ($type === null || isset($found[$type])) {
                continue;
            }
            $found[$type] = true;
            $types[$url] = $type;
            if (count($found) === 2) {
                break;
            }
        }

        return $types;
    }

    /**
     * URL without its scheme ("//host/path"), host lowercased; unchanged when it has none.
     *
     * @param string $url
     * @return string
     */
    public static function schemeless(string $url): string
    {
        if (!preg_match('~^[a-z][a-z0-9+.-]*:(//[^/?#]*)(.*)$~is', $url, $m)) {
            return $url;
        }

        return strtolower($m[1]) . $m[2];
    }

    /**
     * Active store views: [store id, [unsecure base, secure base]] (link URLs, distinct, unsecure first).
     *
     * @return array<int, array{0: int, 1: string[]}>
     */
    private function stores(): array
    {
        $stores = [];
        try {
            foreach ($this->storeManager->getStores(false) as $store) {
                if (!$store->isActive()) {
                    continue;
                }
                $bases = [];
                foreach ([false, true] as $secure) {
                    $base = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $secure);
                    if (preg_match('#^https?://[^\s/]+#i', $base)) {
                        $bases[] = $base;
                    }
                }
                if ($bases !== []) {
                    $stores[] = [(int)$store->getId(), array_values(array_unique($bases))];
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read the store base URLs for the warm-up order: ' . $e->getMessage());
        }

        return $stores;
    }

    /**
     * Store ids and request path (decoded, no leading or trailing slash) of a URL under the longest matching base.
     *
     * @param string $url
     * @param array<string, array<int,int>> $bases schemeless base without trailing slash => store ids
     * @return array{0: int[], 1: string}|null
     */
    private function matchBase(string $url, array $bases): ?array
    {
        $url = self::schemeless($url);
        $best = null;
        foreach (array_keys($bases) as $base) {
            $base = (string)$base;
            if ($url !== $base && !str_starts_with($url, $base . '/')) {
                continue;
            }
            if ($best === null || strlen($base) > strlen($best)) {
                $best = $base;
            }
        }
        if ($best === null) {
            return null;
        }
        $rest = trim(rawurldecode(substr($url, strlen($best))), '/');
        if ($rest === 'index.php') {
            $rest = '';
        }

        return [array_values($bases[$best]), $rest];
    }

    /**
     * Category and product rewrites (no redirects) of these request paths: "store id|path" => type.
     *
     * @param string[] $paths
     * @return array<string,string>
     */
    private function rewriteTypes(array $paths): array
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('url_rewrite');
        $types = [];
        foreach (array_chunk($paths, self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->from($table, ['request_path', 'store_id', 'entity_type'])
                ->where('request_path IN (?)', $chunk)
                ->where('entity_type IN (?)', [self::TYPE_CATEGORY, self::TYPE_PRODUCT])
                ->where('redirect_type = ?', 0);
            foreach ($connection->fetchAll($select) as $row) {
                $types[(int)$row['store_id'] . '|' . (string)$row['request_path']] = (string)$row['entity_type'];
            }
        }

        return $types;
    }
}
