<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\PriceReindexScope;
use Magento\Framework\Indexer\CacheContext;

/**
 * 0.9.4: records which generic tags (cat_c, cat_p) a full price reindex registers in the CacheContext, never changing
 * what Magento registers: the built-in page cache and Varnish are cleaned by them as before. Under cron
 * (Processor::reindexAllInvalid) Magento defers the CacheContext of every indexer until all of them ran and flushes it
 * after PriceReindexPlugin has returned; at that flush (DeferredFlushPlugin) the module ignores a generic tag that only
 * the price reindex registered, since PriceReindexScope already passed on the tags of the changed products.
 * sortOrder -100: sees the call before Magento's defer_cache_cleaning (0), which does not proceed while deferring.
 */
class CacheContextPlugin
{
    /**
     * @param PriceReindexScope $scope
     */
    public function __construct(private readonly PriceReindexScope $scope)
    {
    }

    /**
     * @param CacheContext $subject
     * @param callable $proceed
     * @param array<int|string, mixed> $cacheTags
     * @return CacheContext
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundRegisterTags(CacheContext $subject, callable $proceed, array $cacheTags): CacheContext
    {
        $this->scope->noteRegistered($cacheTags);

        return $proceed($cacheTags);
    }

    /**
     * @param CacheContext $subject
     * @param callable $proceed
     * @param string $cacheTag
     * @param array<int|string, mixed> $ids
     * @return CacheContext
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundRegisterEntities(CacheContext $subject, callable $proceed, $cacheTag, $ids): CacheContext
    {
        if (is_string($cacheTag) && is_array($ids)) {
            $this->scope->noteEntities($cacheTag, $ids);
        }

        return $proceed($cacheTag, $ids);
    }
}
