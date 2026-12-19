<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Verify;

use DuoLabs\LeggerioConnector\Model\ClientHasher;
use DuoLabs\LeggerioConnector\Model\Clock;
use Magento\Framework\App\ResourceConnection;

/**
 * Rate limit of GET /greenlight/verify: at most PER_IP requests per minute from one client (the key of
 * Model\ClientAddress: IPv4 address or IPv6 /64, X-Forwarded-For behind a local proxy) and TOTAL per minute in all
 * (fixed one-minute windows, table greenlight_verify_rate).
 *
 * Each hit is one atomic MySQL upsert ("INSERT ... ON DUPLICATE KEY UPDATE hits = hits + 1" on the primary key
 * scope + window_start, the row is locked for the statement), then the counter is read back. Concurrent requests
 * can only make the value read higher than this request's own count, never lower, so the limit never lets more
 * through than allowed. The Magento cache has no atomic increment (load + save loses counts under concurrency).
 *
 * The IP counter comes first: a client over its own limit is refused without touching the shared counter, so a single
 * address cannot use up the whole minute for everyone. Any error (no table, database down) means "refuse": the route
 * never signs when the limit cannot be checked; check() reports it as ERROR (the route answers the uniform 404),
 * distinct from LIMITED (the route answers 429 with Retry-After). Rows of past windows are removed by the first request
 * of each new window and, on a quiet shop where no request comes, by the cron greenlight_pages_clean (purgeOld()).
 * A client's row holds a keyed hash of its address (ClientHasher), never the address.
 */
class RateLimiter
{
    public const TABLE = 'greenlight_verify_rate';
    public const PER_IP = 10;
    public const TOTAL = 600;
    public const WINDOW = 60;
    public const SCOPE_TOTAL = 'all';

    /**
     * @param ResourceConnection $resource
     * @param Clock $clock
     * @param ClientHasher $clientHasher
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Clock $clock,
        private readonly ClientHasher $clientHasher
    ) {
    }

    /**
     * Count one request and tell whether it is within both limits.
     *
     * @param string $clientKey ClientAddress key (IPv4 address or IPv6 /64)
     * @return bool
     */
    public function allow(string $clientKey): bool
    {
        return $this->check($clientKey)->isAllowed();
    }

    /**
     * Count one request: allowed, limit exceeded (per client or in all; Retry-After = seconds until the current
     * window ends, 1..WINDOW) or error (the limit could not be checked: the caller must refuse, but must not
     * report it as "limit exceeded", which would tell that the database is down).
     *
     * @param string $clientKey ClientAddress key (IPv4 address or IPv6 /64)
     * @return RateDecision
     */
    public function check(string $clientKey): RateDecision
    {
        try {
            $now = $this->clock->now();
            $window = intdiv($now, self::WINDOW) * self::WINDOW;
            $retryAfter = $window + self::WINDOW - $now;
            if ($this->hit($this->ipScope($clientKey), $window) > self::PER_IP) {
                return RateDecision::limited($retryAfter);
            }
            $total = $this->hit(self::SCOPE_TOTAL, $window);
            if ($total === 1) {
                $connection = $this->resource->getConnection();
                $connection->delete($this->table(), ['window_start < ?' => $window]);
            }

            return $total <= self::TOTAL ? RateDecision::allowed() : RateDecision::limited($retryAfter);
        } catch (\Throwable) {
            return RateDecision::error();
        }
    }

    /**
     * Counter key of a client (keyed hash, ClientHasher: the table holds no addresses).
     *
     * @param string $clientKey
     * @return string
     */
    public function ipScope(string $clientKey): string
    {
        return 'ip:' . $this->clientHasher->hash($clientKey);
    }

    /**
     * Remove the rows of past windows (cron greenlight_pages_clean): without a request in a new window the last
     * window's rows would otherwise stay.
     *
     * @return int Rows removed
     */
    public function purgeOld(): int
    {
        $window = intdiv($this->clock->now(), self::WINDOW) * self::WINDOW;

        return (int)$this->resource->getConnection()->delete($this->table(), ['window_start < ?' => $window]);
    }

    /**
     * Count one hit of the scope in the window and return the count read back.
     *
     * @param string $scope
     * @param int $window
     * @return int The counter after this hit
     */
    private function hit(string $scope, int $window): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->table();
        $connection->insertOnDuplicate(
            $table,
            ['scope' => $scope, 'window_start' => $window, 'hits' => 1],
            ['hits' => new \Zend_Db_Expr('hits + 1')]
        );
        $hits = $connection->fetchOne(
            $connection->select()
                ->from($table, ['hits'])
                ->where('scope = ?', $scope)
                ->where('window_start = ?', $window)
        );
        if ($hits === false || $hits === null) {
            throw new \RuntimeException('Rate counter not found');
        }

        return (int)$hits;
    }

    /**
     * Full name of the rate limit table.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }
}
