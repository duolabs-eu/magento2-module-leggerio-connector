<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\Indexer;

use DuoLabs\LeggerioConnector\Model\PriceReindexScope;
use DuoLabs\LeggerioConnector\Model\SearchReindexFlag;
use Magento\Indexer\Model\Indexer;

/**
 * 0.9.4: a full rebuild of the search index (Indexer::reindexAll() of catalogsearch_fulltext, from cron or the CLI)
 * runs inside PriceReindexScope::searchRun(). The flag is read before Magento marks the indexer as working.
 */
class SearchReindexPlugin
{
    /**
     * @param PriceReindexScope $scope
     * @param SearchReindexFlag $flag
     */
    public function __construct(
        private readonly PriceReindexScope $scope,
        private readonly SearchReindexFlag $flag
    ) {
    }

    /**
     * @param Indexer $subject
     * @param callable $proceed
     * @return mixed
     */
    public function aroundReindexAll(Indexer $subject, callable $proceed): mixed
    {
        if ($subject->getId() !== SearchReindexFlag::INDEXER) {
            return $proceed();
        }

        return $this->scope->searchRun($proceed, $this->flag->consume($subject, $this->scope->runId()));
    }
}
