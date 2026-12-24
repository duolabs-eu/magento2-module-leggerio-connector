<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * 0.9.4: the prices a page can show, per product, as one hash (PriceReindexScope compares two of them).
 *
 * Sources, all customer groups and all websites: copies are made for every page cache context (guests, logged-in
 * customer groups, other currencies), so a price of any group can be in a copy. Another display currency is the
 * website's price converted at render time, so the website rows cover it.
 * - catalog_product_index_price: every price column the storefront renders from (price, final_price, min_price,
 *   max_price, tier_price) and tax_class_id. A catalog rule can change min/max_price (listings, configurable and
 *   bundle "as low as") without final_price, so all of them count.
 * - catalogrule_product_price of today in each website's timezone (rule_price): the product page reads it directly,
 *   before the price index is rebuilt (catalogrule_rule invalidates catalog_product_price, which runs later).
 *
 * take() returns null, and the caller treats every page as changed (the behaviour before 0.9.4), when: the price
 * index is split by dimensions (indexer/catalog_product_price/dimensions_mode other than "none": the table names
 * are not fixed), the rows exceed getPriceSnapshotMaxRows() (0 = never compare), or any read fails.
 */
class PriceSnapshot
{
    public const DIMENSIONS_MODE_PATH = 'indexer/catalog_product_price/dimensions_mode';
    private const INDEX_TABLE = 'catalog_product_index_price';
    private const RULE_TABLE = 'catalogrule_product_price';
    private const RELATION_TABLE = 'catalog_product_relation';
    private const PRODUCT_INTERFACE = 'Magento\\Catalog\\Api\\Data\\ProductInterface';
    private const BATCH = 10000;
    private const INDEX_COLUMNS = [
        'customer_group_id', 'website_id', 'tax_class_id', 'price', 'final_price', 'min_price', 'max_price',
        'tier_price',
    ];

    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param TimezoneInterface $timezone
     * @param LoggerInterface $logger
     * @param MetadataPool $metadataPool
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger,
        private readonly MetadataPool $metadataPool
    ) {
    }

    /**
     * Product id => binary hash of its price rows; null when the prices cannot be compared (see the class comment).
     *
     * @return array<int, string>|null
     */
    public function take(): ?array
    {
        try {
            $mode = (string)$this->scopeConfig->getValue(self::DIMENSIONS_MODE_PATH);
            if ($mode !== '' && $mode !== 'none') {
                return null;
            }
            $max = $this->config->getPriceSnapshotMaxRows();
            if ($max <= 0) {
                return null;
            }
            $connection = $this->resource->getConnection();
            $index = $this->resource->getTableName(self::INDEX_TABLE);
            $rules = $this->resource->getTableName(self::RULE_TABLE);
            $ruleWhere = $connection->isTableExists($rules) ? $this->todayCondition() : null;
            $rows = (int)$connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $connection->quoteIdentifier($index)));
            if ($ruleWhere !== null) {
                $rows += (int)$connection->fetchOne(
                    sprintf('SELECT COUNT(*) FROM %s WHERE %s', $connection->quoteIdentifier($rules), $ruleWhere)
                );
            }
            if ($rows > $max) {
                $this->logger->info(sprintf(
                    'Leggerio: %d price rows, more than %d (%s): a price reindex makes every page stale',
                    $rows,
                    $max,
                    Config::XML_PATH_ORIGIN_PRICE_SNAPSHOT_MAX_ROWS
                ));

                return null;
            }
            $hashes = $this->hashRows(
                $index,
                'entity_id',
                implode(', ', self::INDEX_COLUMNS),
                '1 = 1'
            );
            if ($ruleWhere !== null) {
                foreach ($this->hashRows($rules, 'product_id', 'customer_group_id, website_id, rule_price', $ruleWhere) as $id => $hash) {
                    $hashes[$id] = ($hashes[$id] ?? '') . 'r' . $hash;
                }
            }

            return $hashes;
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read the prices before / after a reindex: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Ids of the products whose price rows differ, appeared or disappeared.
     *
     * @param array<int, string> $before
     * @param array<int, string> $after
     * @return list<int>
     */
    public static function changed(array $before, array $after): array // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $ids = [];
        foreach ($after as $id => $hash) {
            if (($before[$id] ?? null) !== $hash) {
                $ids[] = (int)$id;
            }
        }
        foreach ($before as $id => $hash) {
            if (!isset($after[$id])) {
                $ids[] = (int)$id;
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * Product id => binary hash of its rows of $table, read BATCH ids at a time (all rows of a product are in one
     * batch, ordered, so the hash does not depend on the order the database returns them in): memory stays at one
     * batch of rows plus 16 bytes per product, for any catalog size within the row limit.
     *
     * @param string $table
     * @param string $idColumn
     * @param string $columns
     * @param string $where
     * @return array<int, string>
     */
    private function hashRows(string $table, string $idColumn, string $columns, string $where): array
    {
        $connection = $this->resource->getConnection();
        $range = $connection->fetchRow(sprintf(
            'SELECT MIN(%1$s) AS lo, MAX(%1$s) AS hi FROM %2$s WHERE %3$s',
            $idColumn,
            $connection->quoteIdentifier($table),
            $where
        ));
        $hashes = [];
        if (!is_array($range) || $range['lo'] === null) {
            return $hashes;
        }
        for ($from = (int)$range['lo']; $from <= (int)$range['hi']; $from += self::BATCH) {
            $statement = $connection->query(sprintf(
                'SELECT %1$s AS id, %2$s FROM %3$s WHERE (%4$s) AND %1$s BETWEEN %5$d AND %6$d'
                . ' ORDER BY %1$s, customer_group_id, website_id',
                $idColumn,
                $columns,
                $connection->quoteIdentifier($table),
                $where,
                $from,
                $from + self::BATCH - 1
            ));
            $rows = [];
            while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
                $id = (int)$row['id'];
                unset($row['id']);
                $rows[$id][] = implode('|', array_map(
                    static fn ($v): string => $v === null ? '-' : self::number((string)$v),
                    $row
                ));
            }
            foreach ($rows as $id => $lines) {
                $hashes[$id] = hash('xxh128', implode("\n", $lines), true);
            }
        }

        return $hashes;
    }

    /**
     * The changed products and their parents (configurable, grouped, bundle): a parent's page shows its children's
     * prices (swatches, option prices) and carries only its own cat_p_<id>, while its own index row (min / max) need
     * not change when one child's price does.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function withParents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $relation = $this->resource->getTableName(self::RELATION_TABLE);
        if (!$connection->isTableExists($relation)) {
            return $ids;
        }
        $link = $this->metadataPool->getMetadata(self::PRODUCT_INTERFACE)->getLinkField();
        $all = array_fill_keys($ids, true);
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(', ', array_map('intval', $chunk));
            $sql = $link === 'entity_id'
                ? sprintf('SELECT DISTINCT parent_id FROM %s WHERE child_id IN (%s)', $connection->quoteIdentifier($relation), $in)
                // Commerce (staging): parent_id is the row id of the parent's version.
                : sprintf(
                    'SELECT DISTINCT e.entity_id FROM %s r JOIN %s e ON e.%s = r.parent_id WHERE r.child_id IN (%s)',
                    $connection->quoteIdentifier($relation),
                    $connection->quoteIdentifier($this->resource->getTableName('catalog_product_entity')),
                    $link,
                    $in
                );
            foreach ($connection->fetchCol($sql) as $parent) {
                $all[(int)$parent] = true;
            }
        }
        $ids = array_keys($all);
        sort($ids);

        return $ids;
    }

    /**
     * The categories that list these products (catalog_category_product) and their parent categories (an anchor
     * category lists the products of its children), and the store root (level 1: the search results list it as their
     * category), without the tree root (level 0). Ascending ids.
     *
     * @param list<int> $productIds
     * @return list<int>
     */
    public function categoriesOf(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $direct = [];
        foreach (array_chunk($productIds, 1000) as $chunk) {
            $sql = sprintf(
                'SELECT DISTINCT category_id FROM %s WHERE product_id IN (%s)',
                $connection->quoteIdentifier($this->resource->getTableName('catalog_category_product')),
                implode(', ', array_map('intval', $chunk))
            );
            foreach ($connection->fetchCol($sql) as $id) {
                $direct[(int)$id] = true;
            }
        }
        $all = [];
        foreach (array_chunk(array_keys($direct), 1000) as $chunk) {
            $sql = sprintf(
                'SELECT DISTINCT path FROM %s WHERE entity_id IN (%s)',
                $connection->quoteIdentifier($this->resource->getTableName('catalog_category_entity')),
                implode(', ', array_map('intval', $chunk))
            );
            foreach ($connection->fetchCol($sql) as $path) {
                // "1/2/5/9": 1 the tree root (no page), 2 the store root, 5 and 9.
                foreach (array_slice(explode('/', (string)$path), 1) as $id) {
                    if (ctype_digit($id)) {
                        $all[(int)$id] = true;
                    }
                }
            }
        }
        $ids = array_keys($all);
        sort($ids);

        return $ids;
    }

    /**
     * "12.5000" and "12.5" are the same price (MySQL decimal vs. other drivers).
     *
     * @param string $value
     * @return string
     */
    private static function number(string $value): string // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return is_numeric($value) && str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * Rule prices of today, per website in its own timezone (the date the storefront reads).
     *
     * @return string|null SQL condition; null when there is no website
     */
    private function todayCondition(): ?string
    {
        $connection = $this->resource->getConnection();
        $parts = [];
        foreach ($this->storeManager->getWebsites() as $website) {
            $store = $website->getDefaultStore();
            $date = $this->timezone->scopeDate($store ?: null)->format('Y-m-d');
            $parts[] = sprintf(
                '(website_id = %d AND rule_date = %s)',
                (int)$website->getId(),
                $connection->quote($date)
            );
        }

        return $parts === [] ? null : implode(' OR ', $parts);
    }
}
