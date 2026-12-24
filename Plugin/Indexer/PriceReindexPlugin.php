<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\PriceReindexScope;

/**
 * 0.9.4: the full reindexes of catalog_product_price (Magento\Catalog\Model\Indexer\Product\Price) and of the catalog
 * rules (Magento\CatalogRule\Model\Indexer\AbstractIndexer: catalogrule_rule, catalogrule_product) run inside
 * PriceReindexScope: only the pages of products whose price changed go stale, not every page.
 *
 * Declared with sortOrder -100 in etc/di.xml, so this plugin encloses Magento's cache_cleaner_after_reindex (the
 * plugin on ActionInterface that flushes the CacheContext after executeFull()): that flush happens inside the scope.
 * Should another order ever put it outside, its generic tags pass as before 0.9.4 (every page stale).
 */
class PriceReindexPlugin
{
    /**
     * @param PriceReindexScope $scope
     */
    public function __construct(private readonly PriceReindexScope $scope)
    {
    }

    /**
     * @param object $subject
     * @param callable $proceed
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundExecuteFull(object $subject, callable $proceed): mixed
    {
        return $this->scope->run($proceed);
    }
}
