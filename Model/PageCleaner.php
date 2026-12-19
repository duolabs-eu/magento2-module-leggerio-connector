<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Psr\Log\LoggerInterface;

/**
 * Keeps greenlight_page bounded: cron greenlight_pages_clean removes old rows nobody
 * needs, at most Config::getCleanupRows() per run (default 1000), oldest first per pass.
 *
 * Query rows: a row whose URL has a query (?p=2, ?q=x) and is not a sitemap placeholder is removed when no visitor
 * caused a submission of it for Config::getCleanupDays() (default 30): last_seen_at, for rows without one (from
 * before 0.4.3, or only ever submitted by the warm-up / greenlight:submit) submitted_at. updated_at is NOT used here:
 * it is on_update, and every invalidation (each full flush bumps all generations, tag invalidations) rewrites it, so
 * on a shop that flushes more often than the cleanup age it would never expire. Such a row goes
 * even with a current copy: the warm-up does not renew query rows (PageRepository::fetchWarmBatch()), so only
 * visitors keep them; the variant cap counts the same rows (PageRepository::countQueryVariants()). A query row with
 * neither date was never submitted and falls under the rules below.
 *
 * Other rows: a row is removed when it was not changed for the cleanup age (updated_at) and
 * - it has no copy at all: a page nobody visited or warmed for that long, a sitemap placeholder (url_<sha1>, never
 *   has a copy) that the warm-up did not reach for that long (warm-up off; a placeholder still in the sitemap comes
 *   back with the next sitemap import), a failed page without copy; or
 * - it is "failed", or not warmable (warmable = 0: a campaign URL's or visitor-context page), and its copies are
 *   all marked stale.
 * Never removed: any other row with a copy that is not marked stale (greenlight_copy.stale_at NULL), and a
 * "submitted" row within the in-flight window (PageSubmitter::IN_FLIGHT_WINDOW) of its submission. The tag rows and
 * the copies of a removed row go with it (foreign keys ON DELETE CASCADE; the fast layer by PageStore::remove(), a
 * failed removal is logged and the next entry tried).
 *
 * Bounded scan, one pass per index range, each reading at most SCAN_WINDOW index entries per run and continuing after
 * a cursor kept in the Magento cache. Each pass reads in the order of its index (InnoDB appends the primary key ref
 * to a secondary index), so the window needs no filesort: query rows by last_seen_at < cutoff ordered by
 * (last_seen_at, submitted_at, ref), then by last_seen_at IS NULL AND submitted_at < cutoff ordered by
 * (submitted_at, ref) (index GREENLIGHT_PAGE_LAST_SEEN_AT_SUBMITTED_AT serves both), then per state by
 * state = ? AND updated_at < cutoff ordered by (updated_at, ref) (GREENLIGHT_PAGE_STATE_UPDATED_AT). The cursor is the
 * last (order columns..., ref) of the window. Only the rows of the window are checked
 * against the rule and the copy table, so a range with many rows that must stay (ready rows with a current copy) is
 * walked a window per run instead of being scanned completely every 10 minutes; at the end of the range the cursor
 * starts over. A lost cursor (cache flush) only restarts the walk. The DELETE repeats the range and the rule, so a
 * row that got a copy, was seen or was submitted between the read and the DELETE stays.
 *
 * Foreign hosts (0.4.10): before the passes above, a pass removes rows whose URL host is not a host of an active store
 * view's base URL (StoreHosts: secure and unsecure, lower case, no port, no trailing dot), whatever their age, state
 * or copies: the service refuses them (422 invalid_url), e.g. the rows of the old domain after the site moved. The
 * URL is compared in PHP (the host needs parsing), so this pass walks the primary key: at most the scan window of
 * (ref, url) per run after a cursor (the last ref looked at), and the DELETE repeats the refs and URLs read, so a row
 * whose URL changed meanwhile stays unless its new URL is one of the foreign URLs read. It counts against the same
 * per-run limit and logs its own notice. When the store hosts cannot be read (configuration or store table
 * unreadable, no active store view with an http(s) base URL) the pass does nothing: a read failure never makes every
 * row look foreign.
 *
 * The run also removes the new-page counters of past minutes (NewPageGuard::purgeOldWindows(), table greenlight_rate).
 */
class PageCleaner
{
    /** States in the order they are cleaned (most likely junk first). */
    private const STATES = [
        PageRepository::STATE_FAILED,
        PageRepository::STATE_PENDING,
        PageRepository::STATE_STALE,
        PageRepository::STATE_SUBMITTED,
        PageRepository::STATE_READY,
    ];
    private const CHUNK = 500;
    /** Index entries read per pass and run. */
    public const SCAN_WINDOW = 5000;
    private const CURSOR_KEY_PREFIX = 'greenlight_pages_clean_cursor_';
    private const CURSOR_LIFETIME = 86400;
    /** Cursor keys of the query passes (no state has these names). */
    private const PASS_QUERY_SEEN = 'query_seen';
    private const PASS_QUERY_UNSEEN = 'query_unseen';
    /** Cursor key of the foreign host pass. */
    private const PASS_FOREIGN_HOST = 'foreign_host';

    /**
     * @param ResourceConnection $resource
     * @param Config $config
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param CacheInterface $cache Scan cursor per state
     * @param PageStore $pageStore Fast layer of the copies of removed rows
     * @param NewPageGuard $newPageGuard Old rate counters
     * @param StoreHosts $storeHosts Hosts of the store views (foreign host pass)
     * @param int $scanWindow Index entries read per state and run (tests pass a small one)
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly CacheInterface $cache,
        private readonly PageStore $pageStore,
        private readonly NewPageGuard $newPageGuard,
        private readonly StoreHosts $storeHosts,
        private readonly int $scanWindow = self::SCAN_WINDOW
    ) {
    }

    /**
     * Remove old junk rows from the page list and their copies; returns the rows removed.
     *
     * @return int Rows removed
     */
    public function clean(): int
    {
        $this->purgeRateCounters();
        $limit = $this->config->getCleanupRows();
        if ($limit <= 0) {
            return 0;
        }
        $now = $this->clock->now();
        $cutoff = gmdate('Y-m-d H:i:s', $now - $this->config->getCleanupDays() * 86400);
        $inFlight = gmdate('Y-m-d H:i:s', $now - PageSubmitter::IN_FLIGHT_WINDOW);
        $pages = $this->resource->getTableName(PageRepository::TABLE);
        $copies = $this->resource->getTableName('greenlight_copy');

        $foreign = $this->cleanForeignHosts($limit, $pages, $copies);
        $removed = $foreign;
        foreach ($this->passes($pages, $copies, $inFlight, $cutoff) as $key => [$columns, $scanWhere, $condition]) {
            if ($removed >= $limit) {
                break;
            }
            $removed += $this->cleanRange($key, $columns, $scanWhere, $condition, $limit - $removed, $pages, $copies);
        }
        $aged = $removed - $foreign;
        if ($aged > 0) {
            $this->logger->info(sprintf(
                'Leggerio: removed %d page entries not used for %d days (greenlight_pages_clean).',
                $aged,
                $this->config->getCleanupDays()
            ));
        }

        return $removed;
    }

    /**
     * The foreign host pass (see the class comment): one window of the primary key after the cursor.
     *
     * @param int $limit Rows that may be removed in this run
     * @param string $pages
     * @param string $copies
     * @return int Rows removed
     */
    private function cleanForeignHosts(int $limit, string $pages, string $copies): int
    {
        $hosts = $this->storeHosts->getHosts();
        if ($hosts === null || $hosts === []) {
            return 0;
        }
        $connection = $this->resource->getConnection();
        $cursor = $this->loadCursor(self::PASS_FOREIGN_HOST, 1);
        $select = $connection->select()
            ->from($pages, ['ref', 'url'])
            ->order('ref ASC')
            ->limit($this->scanWindow);
        if ($cursor !== null) {
            $select->where('ref > ?', $cursor[0]);
        }
        $window = $connection->fetchAll($select);

        $foreign = [];
        $last = null;
        $stopped = false;
        foreach ($window as $row) {
            if (count($foreign) >= $limit) {
                // Limit reached inside the window: the next run continues after the last row looked at.
                $stopped = true;
                break;
            }
            $last = (string)$row['ref'];
            if (!StoreHosts::hasHost((string)$row['url'], $hosts)) {
                $foreign[$last] = (string)$row['url'];
            }
        }
        $removed = 0;
        foreach (array_chunk($foreign, self::CHUNK, true) as $chunk) {
            $refs = array_map('strval', array_keys($chunk));
            $withCopy = array_map('strval', $connection->fetchCol(
                $connection->select()->distinct()->from($copies, ['ref'])->where('ref IN (?)', $refs)
            ));
            $removed += (int)$connection->delete(
                $pages,
                ['ref IN (?)' => $refs, 'url IN (?)' => array_values(array_unique($chunk))]
            );
            $this->forgetFast($withCopy);
        }
        // End of the table: the next run starts over.
        $this->saveCursor(
            self::PASS_FOREIGN_HOST,
            (!$stopped && count($window) < $this->scanWindow) || $last === null ? null : [$last]
        );
        if ($removed > 0) {
            $this->logger->notice(sprintf(
                'Leggerio: removed %d page entr%s whose URL host is not a host of a store view (%s;'
                . ' greenlight_pages_clean).',
                $removed,
                $removed === 1 ? 'y' : 'ies',
                implode(', ', $hosts)
            ));
        }

        return $removed;
    }

    /**
     * Scan passes in the order they run: cursor key => order columns, range and removal rule.
     *
     * The scan passes in the order they run (see the class comment): cursor key => [order columns before ref (the index
     * order of the range), range of the pass (repeated in the DELETE), removal rule]. The query passes come first: what
     * they remove is junk for sure.
     *
     * @param string $pages
     * @param string $copies
     * @param string $inFlight
     * @param string $cutoff
     * @return array<string, array{0: string[], 1: array<int|string, string>, 2: string}>
     */
    private function passes(string $pages, string $copies, string $inFlight, string $cutoff): array
    {
        $queryRule = $this->queryCondition($pages, $inFlight, $cutoff);
        $passes = [
            self::PASS_QUERY_SEEN => [
                ['last_seen_at', 'submitted_at'],
                ['last_seen_at < ?' => $cutoff],
                $queryRule,
            ],
            self::PASS_QUERY_UNSEEN => [
                ['submitted_at'],
                ['last_seen_at IS NULL', 'submitted_at < ?' => $cutoff],
                $queryRule,
            ],
        ];
        $stateRule = $this->condition($pages, $copies, $inFlight);
        foreach (self::STATES as $state) {
            $passes[$state] = [['updated_at'], ['state = ?' => $state, 'updated_at < ?' => $cutoff], $stateRule];
        }
        // 0.8.6: a "gone" row is aged by failed_at (since when it is gone); its updated_at moves with every recheck.
        $passes[PageRepository::STATE_GONE] = [
            ['failed_at'],
            ['state = ?' => PageRepository::STATE_GONE, 'failed_at < ?' => $cutoff],
            $stateRule,
        ];

        return $passes;
    }

    /**
     * One window of one pass (see the class comment).
     *
     * @param string $key Cursor key of the pass
     * @param string[] $columns Order columns before ref, in index order; the first is a datetime never NULL inside
     *                         the range of the pass, the others may be NULL
     * @param array<int|string,string> $scanWhere Range of the pass: condition => bound value, or a bare condition
     * @param string $condition Removal rule
     * @param int $remaining Rows that may still be removed in this run
     * @param string $pages
     * @param string $copies
     * @return int Rows removed
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    private function cleanRange(
        string $key,
        array $columns,
        array $scanWhere,
        string $condition,
        int $remaining,
        string $pages,
        string $copies
    ): int {
        $connection = $this->resource->getConnection();
        $cursor = $this->loadCursor($key, count($columns) + 1);
        $order = array_merge($columns, ['ref']);
        $select = $connection->select()
            ->from($pages, $order)
            ->limit($this->scanWindow);
        foreach ($order as $column) {
            $select->order($column . ' ASC');
        }
        $this->applyWhere($select, $scanWhere);
        if ($cursor !== null) {
            // The index range starts at the cursor's first column; the rest of the row comparison follows.
            $select->where($columns[0] . ' >= ?', $cursor[0])
                ->where($this->afterCursor($order, $cursor), $cursor[count($cursor) - 1]);
        }
        $window = $connection->fetchAll($select);
        // Range and rule, renumbered (both may hold bare conditions under integer keys); the refs are added per chunk.
        $deleteWhere = array_merge($scanWhere, [$condition]);

        $removed = 0;
        foreach (array_chunk($window, self::CHUNK) as $chunk) {
            if ($removed >= $remaining) {
                // Limit of this run reached inside the window: the cursor stays, the window is read again next run.
                return $removed;
            }
            $refs = array_map(static fn (array $row): string => (string)$row['ref'], $chunk);
            $matching = array_map('strval', $connection->fetchCol(
                $connection->select()
                    ->from($pages, ['ref'])
                    ->where('ref IN (?)', $refs)
                    ->where($condition)
                    ->order(array_map(static fn (string $column): string => $column . ' ASC', $order))
                    ->limit($remaining - $removed)
            ));
            if ($matching === []) {
                continue;
            }
            $withCopy = array_map('strval', $connection->fetchCol(
                $connection->select()->distinct()->from($copies, ['ref'])->where('ref IN (?)', $matching)
            ));
            $removed += (int)$connection->delete(
                $pages,
                ['ref IN (?)' => $matching] + $deleteWhere
            );
            $this->forgetFast($withCopy);
        }
        if ($removed >= $remaining && $window !== []) {
            return $removed;
        }
        $last = end($window);
        $this->saveCursor(
            $key,
            count($window) < $this->scanWindow || $last === false
                ? null
                : array_map(
                    static fn (string $column): ?string => $last[$column] === null ? null : (string)$last[$column],
                    $order
                )
        );

        return $removed;
    }

    /**
     * Build the SQL condition "order columns after the cursor" for keyset paging.
     *
     * SQL: (order columns) > cursor in ascending order, NULL first (MySQL's order). Only the datetimes are quoted
     * (they hold no "?"); the last value, the ref, is left as the one "?" for the caller to bind.
     *
     * @param string[] $order Order columns, ref last
     * @param array<int,string|null> $cursor Values of the order columns
     * @return string
     */
    private function afterCursor(array $order, array $cursor): string
    {
        $connection = $this->resource->getConnection();
        $last = count($order) - 1;
        $alternatives = [];
        $equal = [];
        foreach ($order as $i => $column) {
            $value = $cursor[$i];
            if ($i === $last) {
                $after = $column . ' > ?';
            } elseif ($value === null) {
                $after = $column . ' IS NOT NULL';
            } else {
                $after = $column . ' > ' . $connection->quote($value);
            }
            // phpcs:ignore Magento2.Performance.ForeachArrayMerge -- not accumulated: one small list per cursor column
            $alternatives[] = '(' . implode(' AND ', array_merge($equal, [$after])) . ')';
            $equal[] = $value === null ? $column . ' IS NULL' : $column . ' = ' . $connection->quote($value);
        }

        return implode(' OR ', $alternatives);
    }

    /**
     * Add conditions to a select (a numeric key: condition without a value).
     *
     * @param Select $select
     * @param array<int|string,string> $where condition => bound value, or a bare condition (integer key)
     * @return void
     */
    private function applyWhere(Select $select, array $where): void
    {
        foreach ($where as $condition => $value) {
            if (is_int($condition)) {
                $select->where($value);
            } else {
                $select->where($condition, $value);
            }
        }
    }

    /**
     * SQL: not a "submitted" row within the in-flight window.
     *
     * @param string $pages
     * @param string $inFlight
     * @return string
     */
    private function notInFlight(string $pages, string $inFlight): string
    {
        return sprintf(
            "NOT (%1\$s.state = '%2\$s' AND COALESCE(%1\$s.submitted_at, %1\$s.updated_at) >= '%3\$s')",
            $pages,
            PageRepository::STATE_SUBMITTED,
            $inFlight
        );
    }

    /**
     * The removal rule of the state passes apart from state and age (see the class comment), as SQL on $pages.
     *
     * @param string $pages Page table name (as used in FROM / DELETE)
     * @param string $copies Copy table name
     * @param string $inFlight Start of the in-flight window (UTC datetime)
     * @return string
     */
    private function condition(string $pages, string $copies, string $inFlight): string
    {
        $anyCopy = sprintf('SELECT 1 FROM %1$s gc WHERE gc.ref = %2$s.ref', $copies, $pages);

        return sprintf(
            '%1$s AND NOT EXISTS (%2$s AND gc.stale_at IS NULL)'
            . " AND (NOT EXISTS (%2\$s) OR %3\$s.state IN ('%4\$s', '%5\$s') OR %3\$s.warmable = 0)",
            $this->notInFlight($pages, $inFlight),
            $anyCopy,
            $pages,
            PageRepository::STATE_FAILED,
            PageRepository::STATE_GONE
        );
    }

    /**
     * Build the SQL condition of the removal rule for the query passes.
     *
     * The removal rule of the query passes (see the class comment), as SQL on $pages. The age is
     * COALESCE(last_seen_at, submitted_at) only, never updated_at, which every invalidation moves.
     *
     * @param string $pages
     * @param string $inFlight
     * @param string $cutoff
     * @return string
     */
    private function queryCondition(string $pages, string $inFlight, string $cutoff): string
    {
        return sprintf(
            "%1\$s AND %2\$s AND NOT (%3\$s) AND COALESCE(%4\$s.last_seen_at, %4\$s.submitted_at) < '%5\$s'",
            $this->notInFlight($pages, $inFlight),
            PageRepository::hasQuerySql($pages),
            PageRepository::isPlaceholderSql($pages),
            $pages,
            $cutoff
        );
    }

    /**
     * Remove the fast-layer entries of these pages for every device; failures are logged.
     *
     * @param string[] $refs
     * @return void
     */
    private function forgetFast(array $refs): void
    {
        foreach ($refs as $ref) {
            foreach (DeviceDetector::DEVICES as $device) {
                try {
                    $this->pageStore->remove($ref, $device);
                } catch (\Throwable $e) {
                    // Logged and skipped: the row is gone; the other entries are still removed.
                    $this->logger->warning('Leggerio: cannot remove a cached copy: ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * Cursor where the pass stopped last run, or null to start at the beginning.
     *
     * @param string $key
     * @param int $size Values per cursor (order columns and ref); a cursor of another shape is ignored
     * @return array<int, string|null>|null First and last value never NULL
     */
    private function loadCursor(string $key, int $size): ?array
    {
        try {
            $raw = $this->cache->load(self::CURSOR_KEY_PREFIX . $key);
        } catch (\Throwable) {
            return null;
        }
        $cursor = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($cursor) || !array_is_list($cursor) || count($cursor) !== $size
            || !is_string($cursor[0]) || !is_string($cursor[$size - 1])
        ) {
            return null;
        }
        foreach ($cursor as $value) {
            if ($value !== null && !is_string($value)) {
                return null;
            }
        }

        return $cursor;
    }

    /**
     * Remember where the pass continues next run (null: at the beginning).
     *
     * @param string $key
     * @param array<int,string|null>|null $cursor
     * @return void
     */
    private function saveCursor(string $key, ?array $cursor): void
    {
        try {
            if ($cursor === null) {
                $this->cache->remove(self::CURSOR_KEY_PREFIX . $key);
            } else {
                $this->cache->save(
                    (string)json_encode($cursor),
                    self::CURSOR_KEY_PREFIX . $key,
                    [],
                    self::CURSOR_LIFETIME
                );
            }
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- cursor is optional
            // Without a cursor the next run starts at the beginning of the range.
        }
    }

    /**
     * Remove new-page rate counters of past windows; a failure is logged.
     *
     * @return void
     */
    private function purgeRateCounters(): void
    {
        try {
            $this->newPageGuard->purgeOldWindows();
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot remove old new-page counters: ' . $e->getMessage());
        }
    }
}
