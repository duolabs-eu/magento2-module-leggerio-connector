<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Atomic per-minute counters of the new-page limit (NewPageGuard), table greenlight_rate.
 *
 * increment() is one statement: INSERT ... ON DUPLICATE KEY UPDATE `count` = LAST_INSERT_ID(`count` + 1), with
 * LAST_INSERT_ID(1) for the first hit. The row lock of the upsert serialises concurrent requests, and the value each
 * one set with LAST_INSERT_ID(expr) is read back on the same connection (SELECT LAST_INSERT_ID() is per connection,
 * so no other request can change it in between). Two requests therefore never read the same count, unlike the former
 * load-then-save of a cache key. Called only when a page never seen before is about to be recorded, not per request.
 * Old minutes are removed by the cleanup cron (PageCleaner -> purgeBefore(), index GREENLIGHT_RATE_PERIOD: the primary
 * key starts with bucket). The column name `count` is always quoted: COUNT is a function name, and with the SQL mode
 * IGNORE_SPACE function names become reserved words.
 */
class RateCounter
{
    public const TABLE = 'greenlight_rate';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Raise the counter of $bucket in $period by one and return the new value.
     *
     * @param string $bucket At most 64 characters
     * @param int $period Minute number (unix time / 60)
     * @return int
     * @throws \Throwable A failed write (the caller decides what a failure means)
     */
    public function increment(string $bucket, int $period): int
    {
        $connection = $this->resource->getConnection();
        $connection->query(
            sprintf(
                'INSERT INTO %s (bucket, period, `count`) VALUES (:bucket, :period, LAST_INSERT_ID(1))'
                . ' ON DUPLICATE KEY UPDATE `count` = LAST_INSERT_ID(`count` + 1)',
                $connection->quoteIdentifier($this->resource->getTableName(self::TABLE))
            ),
            ['bucket' => substr($bucket, 0, 64), 'period' => $period]
        );

        return (int)$connection->fetchOne('SELECT LAST_INSERT_ID()');
    }

    /**
     * The counter of $bucket in $period without changing it; 0 when there is none.
     *
     * @param string $bucket
     * @param int $period
     * @return int
     * @throws \Throwable A failed read
     */
    public function current(string $bucket, int $period): int
    {
        $connection = $this->resource->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), ['count'])
                ->where('bucket = ?', substr($bucket, 0, 64))
                ->where('period = ?', $period)
        );
    }

    /**
     * Remove the counters of minutes before $period.
     *
     * @param int $period
     * @return int Rows removed
     */
    public function purgeBefore(int $period): int
    {
        return (int)$this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['period < ?' => $period]
        );
    }
}
