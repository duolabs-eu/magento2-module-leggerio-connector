<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\PriceReindexScope;
use Magento\Indexer\Model\Indexer\DeferredCacheCleaner;
use Magento\Indexer\Model\Indexer\DeferredCacheContext;

/**
 * 0.9.4: Magento's flush of the (deferred) CacheContext runs inside PriceReindexScope::flushing(): the module ignores
 * the generic tags only a price reindex registered (CacheContextPlugin); once the outermost deferral is over, the
 * record is cleared, so a later clean by these tags acts as before.
 */
class DeferredFlushPlugin
{
    /**
     * @param PriceReindexScope $scope
     * @param DeferredCacheContext $deferredContext
     */
    public function __construct(
        private readonly PriceReindexScope $scope,
        private readonly DeferredCacheContext $deferredContext
    ) {
    }

    /**
     * @param DeferredCacheCleaner $subject
     * @param callable $proceed
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundFlush(DeferredCacheCleaner $subject, callable $proceed): mixed
    {
        return $this->scope->flushing($proceed, fn (): bool => $this->deferredContext->isActive());
    }
}
