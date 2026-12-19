<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Origin delivery side of Magento's cache invalidation.
 *
 * - Entity tags (product, category, CMS page / block changed): addTags() only COLLECTS them. Nothing touches the
 *   greenlight_* tables while the entity save transaction is open (CTO requirement: our tables must never make an
 *   entity save fail; a deadlock of our statement inside that transaction made MySQL roll back the admin's save).
 *   The whole invalidation runs once the change is committed, in the commit callback (AfterCommit: the core plugin
 *   ExecuteCommitCallbacks runs it after the outermost COMMIT, at transaction level 0), or at once when no
 *   transaction is open:
 *     1. PageRepository::invalidateByTags(): generation + 1 and "stale" in ONE UPDATE;
 *     2. CopyStore::deleteByTags(): the copies of those pages (table and fast layer);
 *     3. PageStore::cleanByTags(): the fast layer once more;
 *     4. PageRepository::markStaleByTags(): a re-read that catches a page submitted again meanwhile.
 *   Each step is retried on a deadlock / lock wait timeout (AfterCommit::isLockConflict()) after RETRY_BACKOFF_MS
 *   (50, 150, 400 ms; the sleeper is injectable). The whole callback (the record below, the steps, the marker)
 *   runs with the session innodb_lock_wait_timeout lowered
 *   to LOCK_WAIT_SECONDS (AfterCommit::withLockWaitTimeout(), restored afterwards): this runs inside the admin's
 *   save request after its commit, and with the server default (50 s) 4 attempts of a blocked step would hold that
 *   request for minutes (gateway timeout, or FPM kills the worker). The retries of all steps share a budget
 *   (RETRY_BUDGET_SECONDS, 6 s): no retry starts when one more attempt as long as the failed one would not fit,
 *   so the whole callback ends after about 6 s, plus at most LOCK_WAIT_SECONDS for each marker write after the steps
 *   (integration scenario 6j: < 10 s with a session default of 8 s; 6l: a locked marker table costs one short wait).
 *   When it still fails, or on any other error, nothing is thrown: the error is logged with the number of tags and
 *   the persistent marker FullRefreshMarker is set; the next pull (cron, greenlight:run) runs the full-flush
 *   invalidation (applyPendingFullRefresh()) and clears it.
 *   A process killed during the invalidation (FPM timeout, OOM) cannot set the marker: so the invalidation is
 *   recorded FIRST (FullRefreshMarker::begin(): one row of greenlight_pending_invalidation per post-commit batch,
 *   i.e. per committed transaction) and the row is deleted by its id when it is done (end()). A row left behind is
 *   reported by the marker after a grace time and handled by the next pull like a failure. A failure writes a row
 *   of its own (set(), never a read-merge-write), so concurrent failures keep every tag list. Cost: one INSERT and
 *   one DELETE by primary key on that module table (never the core flag table: no index on flag_code there)
 *   per committed transaction that changed tagged entities, autocommit, after the commit (a mass save without an
 *   outer transaction pays it per entity). Chosen over "only after the first failure" because a killed worker never
 *   gets to a first failure. When the row cannot be written, the invalidation still runs (it is only the safety net).
 *   When the marker itself cannot be written (table / database unavailable), the tags are kept for the
 *   shutdown flush for ONE more attempt; if that fails as well, a critical error is logged.
 *   A rolled back transaction never runs the callback (ExecuteCommitCallbacks::afterRollBack() empties the pool):
 *   its tags are dropped, the entity change did not happen. The shutdown flush stays the fallback only for tags
 *   whose callback could not be registered (the transaction level could not be read).
 *
 *   Why this keeps the guarantee (no copy of the old content stored or served after the change) safe although the
 *   generation is raised only after the entity commit: the order is bump, then delete.
 *   - A result stored (claimResult() committed) BEFORE our bump: its copy exists when step 2 runs and is deleted
 *     by it.
 *   - A result claimed AFTER our bump: claimResult() reads the row under its lock and sees the new generation and
 *     "stale" (one UPDATE, never one without the other): refused.
 *   - A claim in flight across the bump: it holds the row lock, our UPDATE waits for it, then step 2 deletes its
 *     copy (integration scenario 1).
 *   - A storefront render that straddles the change (read the old data, submits after our bump): the generation
 *     read before the render (PageSubmitter::readGenerationBeforeRender()) no longer matches at its shutdown write
 *     (saveSubmitted(..., generation)), so it is refused as outdated; a render before the commit whose row is
 *     written before step 1 is invalidated by step 1 itself.
 *   Only the moment of the bump moved (from "with the commit" to "right after it"); a result stored in between is
 *   covered by the delete, as before.
 * - Full flush (cache:flush, cache:clean without types or with full_page, admin flush buttons), applied at
 *   shutdown, i.e. after Magento flushed: copies of another copy format are deleted (copies of another static
 *   version are left to StaticContentMigrator); the others stay and are served as stale ("keep_on_flush", default)
 *   or are deleted ("keep_on_flush" off). Every known page becomes "stale"; the warm-up refreshes them (home,
 *   categories, CMS, products), a batch per run. A failure sets
 *   the full refresh marker as well (inside the short lock wait timeout).
 * - Full refresh from the marker (applyPendingFullRefresh()): the full-flush invalidation, then the copies of the
 *   lost tags are deleted. When the lost tags are not known (more than FullRefreshMarker::MAX_TAGS: "overflow", e.g.
 *   a mass action or import; or none recorded: a failed full flush), EVERY copy is deleted, "keep_on_flush" or not:
 *   a copy of a changed entity must not stay served as stale with its old content.
 *
 * Limit: only transactions of Magento's default connection object are seen (AfterCommit): an entity saved through
 * a different connection object gets the invalidation at once, before that other commit; the generation guard and
 * the delete still apply, a render of the old data committed after it is the documented residual gap.
 *
 * Cleaning only the greenlight_pages cache type is not an event here: it drops the fast layer, nothing else.
 */
class StaleMarker
{
    /** Pauses before the retries of a post-commit invalidation step lost to a lock conflict (ms). */
    public const RETRY_BACKOFF_MS = [50, 150, 400];

    /** Session innodb_lock_wait_timeout (s) of the post-commit invalidation (lowered only, then restored). */
    public const LOCK_WAIT_SECONDS = 2;

    /**
     * Time budget (s) of one post-commit invalidation for its retries: a lock conflict is not retried once less time
     * is left than the failed attempt took (+ pause). Bounds the whole callback (all steps) to about this.
     */
    public const RETRY_BUDGET_SECONDS = 6;

    /**
     * Tags of the open transaction, invalidated by the commit callback (or at once without a transaction).
     *
     * @var array<string, true>
     */
    private array $tags = [];

    /**
     * Tags whose commit callback could not be registered: applied by the shutdown flush.
     *
     * @var array<string, true>
     */
    private array $fallback = [];

    /**
     * Pending rows (FullRefreshMarker::begin()) of the fallback tags, deleted once they are applied.
     *
     * @var int[]
     */
    private array $fallbackPending = [];

    /**
     * The fallback tags come from a failed invalidation: their shutdown attempt is the last one.
     *
     * @var bool
     */
    private bool $fallbackIsRetry = false;

    /**
     * The callback waits in the pool of the open transaction.
     *
     * @var bool
     */
    private bool $awaiting = false;

    /** @var bool */
    private bool $all = false;

    /**
     * A caller handles the full flush itself (withoutFullFlushEvent()): addAll() is ignored meanwhile.
     *
     * @var bool
     */
    private bool $ignoreAll = false;

    /** @var bool */
    private bool $scheduled = false;

    /**
     * The commit callback, one object so it is registered once per transaction.
     *
     * @var \Closure|null
     */
    private ?\Closure $afterCommit = null;

    /** @var \Closure(int): void Pause in milliseconds before a retry */
    private readonly \Closure $sleep;

    /** @var \Closure(): float Monotonic seconds */
    private readonly \Closure $monotonic;

    /**
     * Monotonic start of the running invalidation (retry budget).
     *
     * @var float
     */
    private float $startedAt = 0.0;

    /**
     * @param Config $config
     * @param PageRepository $pageRepository
     * @param CopyStore $copyStore
     * @param PageStore $pageStore
     * @param WarmupQueue $warmupQueue
     * @param FlushDetector $flushDetector
     * @param ShutdownScheduler $shutdownScheduler
     * @param LoggerInterface $logger
     * @param AfterCommit $transaction
     * @param FullRefreshMarker $fullRefresh
     * @param \Closure|null $sleep fn(int $milliseconds): void; null: usleep() (tests pass a recorder)
     * @param \Closure|null $monotonic fn(): float seconds; null: hrtime() (tests pass a fake clock)
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly Config $config,
        private readonly PageRepository $pageRepository,
        private readonly CopyStore $copyStore,
        private readonly PageStore $pageStore,
        private readonly WarmupQueue $warmupQueue,
        private readonly FlushDetector $flushDetector,
        private readonly ShutdownScheduler $shutdownScheduler,
        private readonly LoggerInterface $logger,
        private readonly AfterCommit $transaction,
        private readonly FullRefreshMarker $fullRefresh,
        ?\Closure $sleep = null,
        ?\Closure $monotonic = null
    ) {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        $this->monotonic = $monotonic ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * Collect entity tags to invalidate after the commit (at once without a transaction); never throws.
     *
     * Collect entity tags; invalidated after the commit of the open transaction, or at once without one. Never
     * writes to the database inside a transaction and never throws.
     *
     * @param array<int|string,mixed> $tags
     * @return void
     */
    public function addTags(array $tags): void
    {
        try {
            if (!$this->isActive()) {
                return;
            }
            $new = [];
            foreach ($tags as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $new[$tag] = true;
                }
            }
            if ($new === []) {
                return;
            }
            $callback = $this->afterCommitCallback();
            if ($this->awaiting && !$this->transaction->isWaiting($callback)) {
                // The transaction our callback waited for ended without running it: rolled back. Its entity change
                // did not happen, there is nothing to invalidate for it.
                $this->tags = [];
                $this->awaiting = false;
            }
            $before = $this->tags;
            $this->tags += $new;
            $wasAwaiting = $this->awaiting;
            $this->awaiting = true; // the callback resets it when it runs (at once without a transaction)
            if (!$this->transaction->register($callback)) {
                // Cannot tell whether a transaction is open: leave the new tags to the shutdown flush.
                $this->awaiting = $wasAwaiting;
                $this->tags = $before;
                $this->fallback += $new;
                $this->schedule();
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot collect changed tags: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Mark every page stale at the end of the request (full cache flush).
     *
     * @return void
     */
    public function addAll(): void
    {
        if ($this->ignoreAll || !$this->isActive()) {
            return;
        }
        $this->all = true;
        $this->schedule();
    }

    /**
     * Run $action (e.g. cleaning the full_page cache type, which dispatches adminhtml_cache_refresh_type) without the
     * full flush that event would schedule: the caller applies it itself (DeliveryConfigWatcher). Other observers of
     * the event (Varnish purge by Magento_CacheInvalidate) still run.
     *
     * @param callable $action
     * @return void
     */
    public function withoutFullFlushEvent(callable $action): void
    {
        $previous = $this->ignoreAll;
        $this->ignoreAll = true;
        try {
            $action();
        } finally {
            $this->ignoreAll = $previous;
        }
    }

    /**
     * Shutdown: tags whose callback could not be registered, then a full flush. Tags still waiting for a commit
     * belong to a transaction that was rolled back or is never committed (an open transaction is rolled back when
     * the connection closes): dropped. Never throws.
     *
     * @return void
     */
    public function flush(): void
    {
        $all = $this->all;
        $this->all = false;
        $this->scheduled = false;
        if ($this->awaiting && !$this->transaction->isWaiting($this->afterCommitCallback())) {
            $this->tags = [];
            $this->awaiting = false;
        }
        $fallback = array_map('strval', array_keys($this->fallback));
        $pending = $this->fallbackPending;
        $lastAttempt = $this->fallbackIsRetry;
        $this->fallback = [];
        $this->fallbackPending = [];
        $this->fallbackIsRetry = false;
        if ($fallback !== []) {
            $this->invalidate($fallback, $lastAttempt, $pending);
        }
        if (!$all) {
            return;
        }
        try {
            $this->applyFullFlush();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot mark pages stale: ' . $e->getMessage(), ['exception' => $e]);
            $reason = 'full flush failed: ' . $e->getMessage();
            try {
                $this->transaction->withLockWaitTimeout(
                    self::LOCK_WAIT_SECONDS,
                    fn () => $this->requestFullRefresh($reason, [], [], true)
                );
            } catch (\Throwable $inner) {
                $this->logger->critical('Leggerio: cannot record a failed full flush: ' . $inner->getMessage());
            }
        }
    }

    /**
     * The full refresh a failed (or interrupted) post-commit invalidation asked for (FullRefreshMarker), if any: the
     * full-flush invalidation (applyFullFlush(): generation + 1 and "stale" for every page in one UPDATE, then the
     * copies), then the copies of the tags that were lost are deleted, as their invalidation would have; then the
     * marker is cleared. When the lost tags are not known (overflow, or none recorded), every copy is deleted
     * instead, whatever "keep_on_flush" says (applyFullFlush(true)): with copies only marked stale, those of the
     * changed entities would keep being served with their old content. Called first by every pull (ResultsPuller).
     * A failure throws and leaves the marker for the next pull.
     *
     * @return array{deleted: int, stale: int, pages: int, tags: int, since: int}|null Null: no refresh was needed
     */
    public function applyPendingFullRefresh(): ?array
    {
        $pending = $this->fullRefresh->get();
        if ($pending === null) {
            return null;
        }
        $tagsKnown = !($pending['overflow'] ?? false) && $pending['tags'] !== [];
        $done = $this->applyFullFlush(!$tagsKnown);
        if ($tagsKnown) {
            // After the bump above: bump-then-delete, as in the post-commit invalidation.
            $done['deleted'] += $this->copyStore->deleteByTags($pending['tags']);
        }
        $this->fullRefresh->clear($pending);
        $this->logger->warning(sprintf(
            'Leggerio: full refresh done (requested %d time(s) since %s: %s; %s): %d page(s) to refresh, %d copies'
            . ' deleted, %d marked stale',
            $pending['count'],
            gmdate('Y-m-d H:i:s', $pending['since']),
            $pending['reason'],
            $tagsKnown ? count($pending['tags']) . ' lost tag(s)' : 'lost tags unknown, every copy deleted',
            $done['pages'],
            $done['deleted'],
            $done['stale']
        ));

        return $done + ['tags' => count($pending['tags']), 'since' => $pending['since']];
    }

    /**
     * The commit callback: invalidates the tags of the committed transaction. Never throws.
     *
     * @return \Closure
     */
    private function afterCommitCallback(): \Closure
    {
        return $this->afterCommit ??= function (): void {
            $this->awaiting = false;
            $tags = array_map('strval', array_keys($this->tags));
            $this->tags = [];
            if ($tags !== []) {
                $this->invalidate($tags);
            }
        };
    }

    /**
     * The invalidation of committed entity changes (see the class comment), with every statement of it (the pending
     * record, the steps, the marker) inside the short session lock wait timeout. Never throws: what cannot be applied
     * sets the full refresh marker (or, when that cannot be written either, goes to the shutdown flush once more).
     *
     * @param string[] $tags
     * @param bool $lastAttempt The shutdown retry of a failed invalidation: no further fallback
     * @param int[] $inherited Pending rows of an earlier attempt of these tags, deleted with this one's
     * @return void
     */
    private function invalidate(array $tags, bool $lastAttempt = false, array $inherited = []): void
    {
        try {
            $this->transaction->withLockWaitTimeout(
                self::LOCK_WAIT_SECONDS,
                fn () => $this->invalidateWithShortLockWait($tags, $lastAttempt, $inherited)
            );
        } catch (\Throwable $e) {
            $this->logger->critical(
                'Leggerio: post-commit invalidation of ' . count($tags) . ' tag(s) aborted: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Invalidate the tags with a short lock wait, recording them first so a failed attempt is retried.
     *
     * @param string[] $tags
     * @param bool $lastAttempt
     * @param int[] $inherited
     * @return void
     */
    private function invalidateWithShortLockWait(array $tags, bool $lastAttempt, array $inherited): void
    {
        $pending = $inherited;
        // The retry budget counts the record as well: the whole callback stays bounded.
        $this->startedAt = ($this->monotonic)();
        try {
            $pending[] = $this->fullRefresh->begin($tags);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Leggerio: cannot record the post-commit invalidation of ' . count($tags) . ' tag(s) before running'
                . ' it: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
        try {
            $this->retrying(fn () => $this->pageRepository->invalidateByTags($tags));
            $this->retrying(fn () => $this->copyStore->deleteByTags($tags));
            $this->pageStore->cleanByTags($tags);
            $this->retrying(fn () => $this->pageRepository->markStaleByTags($tags));
        } catch (\Throwable $e) {
            $conflict = $this->transaction->isLockConflict($e);
            $this->logger->error(sprintf(
                'Leggerio: invalidation of %d changed tag(s) failed after the entity commit (%s): %s. The entity'
                . ' change is saved; a full refresh runs with the next pull (cron or bin/magento greenlight:run).',
                count($tags),
                $conflict ? sprintf('lock conflict, retries or their %d s budget used up', self::RETRY_BUDGET_SECONDS)
                    : 'error',
                $e->getMessage()
            ), ['exception' => $e, 'tags' => count($tags)]);
            $this->requestFullRefresh(
                ($conflict ? 'lock conflict' : 'error') . ' in the post-commit invalidation: ' . $e->getMessage(),
                $tags,
                $pending,
                $lastAttempt
            );

            return;
        }
        $this->endPending($pending);
    }

    /**
     * Delete the records of finished invalidations; a failure is logged.
     *
     * @param int[] $pending
     * @return void
     */
    private function endPending(array $pending): void
    {
        if ($pending === []) {
            return;
        }
        try {
            $this->fullRefresh->end($pending);
        } catch (\Throwable $e) {
            // The row stays: the next pull runs one full refresh more than needed, nothing is lost.
            $this->logger->warning(
                'Leggerio: cannot delete the record of a finished invalidation: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Run a step; on a deadlock / lock wait timeout run it again after each pause of RETRY_BACKOFF_MS, as long as
     * the retry budget of the invalidation (RETRY_BUDGET_SECONDS) leaves room for one more attempt as long as the
     * failed one.
     *
     * @param callable $step
     * @return void
     * @throws \Throwable The last lock conflict, or any other error at once
     */
    private function retrying(callable $step): void
    {
        $pauses = self::RETRY_BACKOFF_MS;
        while (true) {
            $attemptStarted = ($this->monotonic)();
            try {
                $step();

                return;
            } catch (\Throwable $e) {
                if ($pauses === [] || !$this->transaction->isLockConflict($e)) {
                    throw $e;
                }
                // The next attempt may take as long as this one (a lock wait timeout: the whole wait; a deadlock:
                // almost nothing).
                $now = ($this->monotonic)();
                $left = self::RETRY_BUDGET_SECONDS - ($now - $this->startedAt);
                if ($left < ($now - $attemptStarted) + $pauses[0] / 1000) {
                    throw $e;
                }
            }
            ($this->sleep)(array_shift($pauses));
        }
    }

    /**
     * Set the marker; its pending rows are then no longer needed. When the marker cannot be written, the tags go to
     * the shutdown flush for one more attempt (with their pending rows, which stay in the table as the record of the
     * lost invalidation should that attempt fail too); without a further attempt a critical error is logged.
     *
     * @param string $reason
     * @param string[] $tags
     * @param int[] $pending Pending rows of this invalidation
     * @param bool $lastAttempt
     * @return void
     */
    private function requestFullRefresh(string $reason, array $tags, array $pending, bool $lastAttempt): void
    {
        try {
            $this->fullRefresh->set($reason, $tags);
        } catch (\Throwable $e) {
            if (!$lastAttempt && $tags !== []) {
                $this->logger->error(
                    'Leggerio: cannot record that a full refresh is needed (' . count($tags) . ' tag(s) not'
                    . ' invalidated): ' . $e->getMessage() . '. The invalidation is tried once more at the end of'
                    . ' the request.',
                    ['exception' => $e]
                );
                foreach ($tags as $tag) {
                    $this->fallback[$tag] = true;
                }
                $this->fallbackPending = array_merge($this->fallbackPending, $pending);
                $this->fallbackIsRetry = true;
                $this->schedule();

                return;
            }
            $this->logger->critical(
                'Leggerio: cannot record that a full refresh is needed (' . count($tags) . ' tag(s) not invalidated): '
                . $e->getMessage() . '. Run bin/magento cache:flush full_page to refresh every page.',
                ['exception' => $e]
            );

            return;
        }
        $this->endPending($pending);
    }

    /**
     * Full cache flush, now (also used by the pull cron when FlushDetector noticed a flush without event).
     *
     * @param bool $deleteAll Delete every copy even with "keep_on_flush" (full refresh with unknown lost tags)
     * @return array{deleted: int, stale: int, pages: int} pages: rendered pages to refresh (every row is
     *                                                     invalidated; sitemap placeholders are not counted)
     */
    public function applyFullFlush(bool $deleteAll = false): array
    {
        $stale = 0;
        // Generation + 1 and "stale" for every page in ONE UPDATE, before any copy changes.
        $this->pageRepository->bumpAllGenerations();
        $pages = $this->pageRepository->countPages();
        if (!$deleteAll && $this->config->isKeepOnFlush()) {
            $deleted = $this->copyStore->deleteMismatched();
            $stale = $this->copyStore->markAllStale();
        } else {
            $deleted = $this->copyStore->deleteAll();
        }
        if ($this->config->isAutoWarmAfterFlush()) {
            // Starts the warm-up run (the pages are already stale).
            $this->warmupQueue->resubmitAll();
        }
        $this->flushDetector->remember();

        return ['deleted' => $deleted, 'stale' => $stale, 'pages' => $pages];
    }

    /**
     * Whether origin delivery is active (false when the setting cannot be read).
     *
     * @return bool
     */
    private function isActive(): bool
    {
        try {
            return $this->config->isOriginActive();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Schedule the invalidation for the end of the request once.
     *
     * @return void
     */
    private function schedule(): void
    {
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        $this->shutdownScheduler->schedule(function (): void {
            $this->flush();
        });
    }
}
