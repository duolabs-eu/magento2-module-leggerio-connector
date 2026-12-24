<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Indexer\Config\DependencyInfoProviderInterface;
use Magento\Framework\Indexer\IndexerInterface;
use Magento\Framework\Indexer\StateInterface;
use Magento\Indexer\Model\Indexer\State;
use Psr\Log\LoggerInterface;

/**
 * 0.9.4: whether the next full search reindex was asked only by a price change (stand, 24.12.2026).
 *
 * The nightly catalog rule run (DailyCatalogUpdate) invalidates catalogrule_rule; Magento's DependencyDecorator
 * invalidates the indexers that depend on it as well: catalog_product_price, and catalogsearch_fulltext after it.
 * indexer_reindex_all_invalid then rebuilds the search index in full, and with the search indexer on "Update by
 * Schedule" Magento's IndexerHandler registers cat_c_<id> of every category of every product: every page (the menu
 * carries all of them) went stale although only one price changed.
 *
 * The flag (Magento's `flag` table, as the two cron jobs run in different processes) is set only when the search
 * indexer goes from valid to invalid inside DependencyDecorator::invalidate() of a price indexer (CHAIN). Any other
 * invalidation of the search indexer clears it, and so does the invalidation of any other indexer the search index
 * depends on (category products, stock): DependencyDecorator skips a search index already invalid, so its state is
 * not saved again then. It is used once: consume() deletes it before the rebuild starts, and
 * it is honoured only within TTL, while the indexer is still invalid, and when the search changelog (mview, the
 * changes of products, categories, stock made meanwhile) is empty, as a full rebuild takes those in. In any doubt
 * (no flag, an error) consume() says no and every tag passes as before.
 *
 * Bound to one price run (security review N2 of #656): the first full price reindex after the flag was set claims it
 * for its process (claim(), a random run id); consume() honours it only for that id. A flag left by an interrupted
 * night, claimed by another process, is dropped by the next price run, so a later run never takes the old one.
 */
class SearchReindexFlag
{
    public const CODE = 'leggerio_search_price_only';
    public const INDEXER = 'catalogsearch_fulltext';
    /** The price indexers whose invalidation invalidates the search index by dependency. */
    public const CHAIN = ['catalogrule_rule', 'catalogrule_product', 'catalog_product_price'];
    public const TTL = 86400;

    /**
     * @var int Depth of DependencyDecorator::invalidate() of a CHAIN indexer
     */
    private int $chainDepth = 0;

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * @param FlagManager $flagManager
     * @param LoggerInterface $logger
     * @param DependencyInfoProviderInterface $dependencies
     * @param callable|null $clock
     */
    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly LoggerInterface $logger,
        private readonly DependencyInfoProviderInterface $dependencies,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * DependencyDecorator::invalidate() of an indexer (DependencyInvalidatePlugin).
     *
     * @param string $indexerId
     * @param callable $invalidate
     * @return mixed
     */
    public function invalidating(string $indexerId, callable $invalidate): mixed
    {
        if (!in_array($indexerId, self::CHAIN, true)) {
            if ($this->chainDepth === 0 && $indexerId !== self::INDEXER && $this->feedsSearch($indexerId)) {
                $this->clear(); // another reason for the rebuild: in doubt, every tag passes
            }

            return $invalidate();
        }
        $this->chainDepth++;
        try {
            return $invalidate();
        } finally {
            $this->chainDepth--;
        }
    }

    /**
     * An indexer state about to be saved (IndexerStatePlugin): sets or clears the flag for the search indexer.
     *
     * @param State $state
     * @return void
     */
    public function stateSaving(State $state): void
    {
        if ($state->getIndexerId() !== self::INDEXER || $state->getStatus() !== StateInterface::STATUS_INVALID) {
            return;
        }
        try {
            if ($this->chainDepth === 0) {
                $this->flagManager->deleteFlag(self::CODE); // invalidated for another reason
            } elseif ($state->getOrigData('status') === StateInterface::STATUS_VALID) {
                $this->flagManager->saveFlag(self::CODE, ['at' => ($this->clock)()]);
            }
            // In the chain but already invalid (a second path of the same chain, or invalid before): unchanged.
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot record why the search index is invalid: ' . $e->getMessage());
            $this->clear();
        }
    }

    /**
     * The search indexer is about to be rebuilt in full: true when only a price change asked for it. One use.
     *
     * @param IndexerInterface $indexer
     * @return bool
     */
    public function consume(IndexerInterface $indexer, string $runId): bool
    {
        try {
            $data = $this->flagManager->getFlagData(self::CODE);
            if ($data === null) {
                return false;
            }
            $this->flagManager->deleteFlag(self::CODE);
            if (!is_array($data) || ($data['run'] ?? null) !== $runId || $runId === '') {
                return false; // not claimed by a price run of this process
            }
            $at = isset($data['at']) && is_int($data['at']) ? $data['at'] : null;
            $age = $at === null ? null : ($this->clock)() - $at;
            if ($age === null || $age < 0 || $age > self::TTL) {
                return false;
            }
            if (!$indexer->isInvalid()) {
                return false; // rebuilt meanwhile: not the night's chain
            }
            $view = $indexer->getView();
            if (!$view->isEnabled()) {
                return false; // "Update on Save": Magento registers no category tags for a full rebuild anyway
            }
            if ((int)$view->getChangelog()->getVersion() > (int)$view->getState()->getVersionId()) {
                return false; // changes of products / categories wait in the changelog: the rebuild takes them in
            }

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read why the search index is invalid: ' . $e->getMessage());
            $this->clear();

            return false;
        }
    }

    /**
     * A full price reindex starts (PriceReindexScope::run()): an unclaimed flag becomes this run's; one claimed by
     * another run is from a night that did not finish and is dropped.
     *
     * @param string $runId
     * @return void
     */
    public function claim(string $runId): void
    {
        try {
            $data = $this->flagManager->getFlagData(self::CODE);
            if ($data === null) {
                return;
            }
            if (!is_array($data) || isset($data['run'])) {
                if (!is_array($data) || $data['run'] !== $runId) {
                    $this->flagManager->deleteFlag(self::CODE);
                }

                return;
            }
            $this->flagManager->saveFlag(self::CODE, $data + ['run' => $runId]);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot record why the search index is invalid: ' . $e->getMessage());
            $this->clear();
        }
    }

    /**
     * @param string $indexerId
     * @return bool the search index depends on this indexer
     */
    private function feedsSearch(string $indexerId): bool
    {
        try {
            return in_array(self::INDEXER, $this->dependencies->getIndexerIdsToRunAfter($indexerId), true);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @return void
     */
    private function clear(): void
    {
        try {
            $this->flagManager->deleteFlag(self::CODE);
        } catch (\Throwable) {
            // nothing more to do: consume() treats an unreadable flag as no
        }
    }
}
