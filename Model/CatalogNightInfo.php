<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;

/**
 * 0.9.4, progress report (cache.searchIndexer, cache.catalogRules): what decides whether the night's catalog rule run
 * rebuilds the shop's pages. Only the search indexer's mode and a count: no rule names, no customer data.
 */
class CatalogNightInfo
{
    /**
     * @param IndexerRegistry $indexerRegistry
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly IndexerRegistry $indexerRegistry,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @return string|null "schedule" (Update by Schedule), "save" (Update on Save), null when unknown
     */
    public function searchIndexer(): ?string
    {
        try {
            return $this->indexerRegistry->get(SearchReindexFlag::INDEXER)->isScheduled() ? 'schedule' : 'save';
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return int|null Active catalog price rules, null when unknown
     */
    public function catalogRules(): ?int
    {
        try {
            $connection = $this->resource->getConnection();
            $table = $this->resource->getTableName('catalogrule');
            if (!$connection->isTableExists($table)) {
                return null;
            }

            return (int)$connection->fetchOne(
                $connection->select()->from($table, ['n' => new \Zend_Db_Expr('COUNT(*)')])->where('is_active = ?', 1)
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
