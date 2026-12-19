<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Persistent record of post-commit invalidations that may not have been applied: the "full refresh needed" marker.
 *
 * Table greenlight_pending_invalidation (module-owned, PRIMARY id auto-increment, INDEX due_at), one row per record,
 * never a shared row:
 * - begin(): written BEFORE a post-commit invalidation starts (reason NULL, due PENDING_GRACE_SECONDS later); end()
 *   deletes it by primary key when the invalidation is done. A process killed in between (FPM timeout, OOM) leaves
 *   its row, which becomes due after the grace time (longer than any running invalidation, bounded by the short lock
 *   wait timeout and the retry budget of StaleMarker).
 * - set(): written when an invalidation could not be applied (repeated lock conflicts or any other error, see
 *   StaleMarker) or a full flush failed: due at once, with the reason and up to MAX_TAGS lost tags (overflow: more
 *   were lost). A new row per failure: two processes failing at the same moment keep both tag lists (no
 *   read-merge-write).
 * Each call is one INSERT, or one DELETE by primary key, autocommit: rows of other processes are never read or locked
 * on the request path. The core flag table is not used for this: it has no index on flag_code, so a DELETE by code
 * would scan it and lock every flag row.
 *
 * The next pull (cron greenlight_pull or bin/magento greenlight:run, ResultsPuller) reads the due rows (get(), a
 * range read on due_at, at pull time only), runs the full-flush invalidation (StaleMarker::applyPendingFullRefresh())
 * and deletes exactly the rows it handled (clear()); a row written meanwhile is left for the next pull.
 */
class FullRefreshMarker
{
    public const TABLE = 'greenlight_pending_invalidation';
    public const MAX_TAGS = 2000;
    /** A pending row younger than this may belong to an invalidation still running: not reported yet. */
    public const PENDING_GRACE_SECONDS = 120;
    /** Rows read by one pull; a full batch means "refresh everything" (overflow). */
    public const MAX_ROWS_PER_PULL = 500;
    private const INTERRUPTED = 'post-commit invalidation interrupted (the process ended before it finished)';

    /**
     * @param Clock $clock
     * @param ResourceConnection $resource
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * Record that a full refresh is needed (a failed invalidation or full flush): a new row, due at once.
     *
     * @param string $reason
     * @param string[] $tags Tags whose invalidation was lost
     * @return int Id of the row
     * @throws \Throwable The row could not be written
     */
    public function set(string $reason, array $tags = []): int
    {
        return $this->insert($tags, substr($reason, 0, 500), 0);
    }

    /**
     * Record a post-commit invalidation about to run (see the class comment).
     *
     * @param string[] $tags
     * @return int Id of the pending row, for end()
     * @throws \Throwable The row could not be written
     */
    public function begin(array $tags): int
    {
        return $this->insert($tags, null, self::PENDING_GRACE_SECONDS);
    }

    /**
     * The invalidations recorded by begin() are done (or handed over to a set() row): delete their rows by primary key.
     *
     * @param array<int,mixed> $ids
     * @return void
     * @throws \Throwable
     */
    public function end(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => is_int($id) || (is_string($id) && ctype_digit($id)) ? (int)$id : 0, $ids),
            static fn (int $id) => $id > 0
        )));
        if ($ids !== []) {
            $this->resource->getConnection()->delete($this->table(), ['id IN (?)' => $ids]);
        }
    }

    /**
     * The due rows merged: the failures and the pending rows older than PENDING_GRACE_SECONDS.
     *
     * @return array{since: int, at: int, count: int, reason: string, tags: string[], overflow: bool,
     *               pending: int[]}|null Null: no full refresh needed
     */
    public function get(): ?array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            'SELECT id, tags, overflow, reason, created_at FROM ' . $connection->quoteIdentifier($this->table())
            . ' WHERE due_at <= ? ORDER BY id LIMIT ' . self::MAX_ROWS_PER_PULL,
            [$this->clock->now()]
        );
        if ($rows === []) {
            return null;
        }
        // Many leftover rows (cron off, pulls failing): read a bounded batch and refresh everything instead of
        // merging an unbounded tag list; the rows beyond the batch are handled by the next pull.
        $result = ['since' => PHP_INT_MAX, 'at' => 0, 'count' => 0, 'reason' => self::INTERRUPTED, 'tags' => [],
            'overflow' => count($rows) >= self::MAX_ROWS_PER_PULL, 'pending' => []];
        foreach ($rows as $row) {
            $tags = is_string($row['tags'] ?? null) ? json_decode($row['tags'], true) : null;
            [$result['tags'], $overflow] = self::mergeTags($result['tags'], is_array($tags) ? $tags : []);
            // An unreadable row lost its tags: delete every copy.
            $result['overflow'] = $result['overflow'] || $overflow || (bool)($row['overflow'] ?? false)
                || !is_array($tags);
            $at = (int)($row['created_at'] ?? 0);
            $result['since'] = min($result['since'], $at);
            $result['at'] = max($result['at'], $at);
            $result['count']++;
            $result['pending'][] = (int)$row['id'];
            if (is_string($row['reason'] ?? null) && $row['reason'] !== '') {
                $result['reason'] = $row['reason']; // the last failure's; interrupted rows are only counted
            }
        }

        return $result;
    }

    /**
     * Delete the rows that were handled; rows written meanwhile stay.
     *
     * Delete the rows that were handled (what get() returned before the refresh). Rows written meanwhile stay: the
     * next pull refreshes again.
     *
     * @param array{pending?:int[]} $handled
     * @return void
     * @throws \Throwable
     */
    public function clear(array $handled): void
    {
        $this->end($handled['pending'] ?? []);
    }

    /**
     * Insert a refresh row with the tags, reason and due time; returns its ID.
     *
     * @param string[] $tags
     * @param string|null $reason
     * @param int $dueIn
     * @return int
     */
    private function insert(array $tags, ?string $reason, int $dueIn): int
    {
        [$kept, $overflow] = self::mergeTags([], $tags);
        $now = $this->clock->now();
        $connection = $this->resource->getConnection();
        $connection->insert($this->table(), [
            'tags' => json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'overflow' => $overflow ? 1 : 0,
            'reason' => $reason,
            'created_at' => $now,
            'due_at' => $now + $dueIn,
        ]);

        return (int)$connection->lastInsertId($this->table());
    }

    /**
     * Merge tag lists without duplicates, capped at MAX_TAGS; returns the tags and whether some were cut.
     *
     * @param array<int,mixed> $kept
     * @param array<int,mixed> $tags
     * @return array{0: string[], 1: bool} Up to MAX_TAGS distinct tags, more were given
     */
    private static function mergeTags( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        array $kept,
        array $tags
    ): array {
        $all = [];
        foreach (array_merge($kept, $tags) as $tag) {
            if (is_string($tag) && $tag !== '') {
                $all[$tag] = true;
            }
        }

        return [array_slice(array_map('strval', array_keys($all)), 0, self::MAX_TAGS), count($all) > self::MAX_TAGS];
    }

    /**
     * Full name of the refresh marker table.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
