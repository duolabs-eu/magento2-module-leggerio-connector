<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Model\CallbackPool;

/**
 * Runs a callback once the change made so far on Magento's default connection is committed.
 *
 * register() does exactly one of three things:
 * - A transaction is open (getTransactionLevel() > 0): the callback is attached to
 *   Magento\Framework\Model\CallbackPool under spl_object_hash() of the default connection object, the pool that
 *   AbstractResource::addCommitCallback() of every resource model uses. The core plugin
 *   Magento\Framework\Model\ExecuteCommitCallbacks (app/etc/di.xml, on AdapterInterface) runs the pool in
 *   afterCommit() only when the transaction level is back at 0, i.e. after the outermost COMMIT; an inner (nested)
 *   commit runs nothing. Its afterRollBack() clears the whole pool on ANY rollBack(), a nested one included (the
 *   outer commit then fails anyway: Magento refuses to commit a partly rolled back transaction): a rolled back change
 *   never runs the callback. The plugin catches and logs what a callback throws.
 * - No transaction is open: the callback runs at once, inside register() (the change is already visible).
 * - The level cannot be read or the pool cannot be used (exception): nothing is registered or run, register()
 *   returns false.
 * In the third case only the caller's own shutdown fallback (StaleMarker::flush() via ShutdownScheduler) applies the
 * work. A transaction rolled back (or never committed in this process) never runs the callback; isWaiting() tells
 * the caller so (StaleMarker then drops the tags of that transaction: its change did not happen).
 *
 * Cost: O(1) per call. The pool is read without emptying it (the private static array of CallbackPool, read by
 * reflection: a copy-on-write array, no copy is made) and the position at which register() attached a callback is
 * remembered: it is still waiting while the pool of its connection holds that same object at that position (the pool
 * is only ever appended to, or emptied as a whole by the commit / rollBack plugin). So a transaction that saves
 * thousands of entities registers ONE callback and checks it in constant time (StaleMarker::addTags() appends the
 * tags to its buffer). Should the pool not be readable that way, the old method is used: take the waiting callbacks
 * and put them back in order (O(n) per call).
 *
 * Limit: only the default connection object is watched (resource models share it: ResourceConnection keeps one
 * object per connection name). An entity saved through a different connection object (a split database / separate
 * checkout or sales connection, an indexer or consumer that opens its own connection) has its transaction invisible
 * here: the level reads 0 and the callback runs at once, BEFORE that other transaction commits. A concurrent request
 * can then still read the old data and store it again (documented residual gap: the next change or full flush
 * refreshes the page).
 */
class AfterCommit
{
    /** MySQL: 1213 deadlock (SQLSTATE 40001), 1205 lock wait timeout. */
    private const LOCK_ERRORS = [1205, 1213];

    /** @var \ReflectionProperty|false|null CallbackPool::$commitCallbacks; false: not readable */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting -- the sniff rejects false/null in the type
    private static \ReflectionProperty|false|null $poolProperty = null;

    /**
     * Where register() attached a callback: spl_object_id => [pool key, index]. A stale entry is harmless: the
     * object found at that position is compared by identity.
     *
     * @var array<int, array{0: string, 1: int}>
     */
    private array $positions = [];

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Whether a database transaction is open (false when the connection fails).
     *
     * @return bool A transaction is open on the default connection
     */
    public function inTransaction(): bool
    {
        try {
            return (int)$this->resource->getConnection()->getTransactionLevel() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Run the callback after the commit of the open transaction, or now when none is open (see the class comment).
     *
     * Registered once: the same callback object is not added again while it still waits for this commit.
     *
     * @param callable $callback Must not throw
     * @return bool True: run now or waiting for the commit. False: could not register, nothing was run; the caller
     *              keeps its work for its shutdown fallback
     */
    public function register(callable $callback): bool
    {
        try {
            $connection = $this->resource->getConnection();
            $level = (int)$connection->getTransactionLevel();
            if ($level > 0) {
                $key = spl_object_hash($connection);
                $pool = self::readPool();
                if ($pool === null) {
                    $this->registerByDraining($key, $callback);

                    return true;
                }
                if ($this->isWaitingIn($pool, $key, $callback)) {
                    return true;
                }
                $index = count($pool[$key] ?? []);
                CallbackPool::attach($key, $callback);
                if (is_object($callback)) {
                    $this->positions[spl_object_id($callback)] = [$key, $index];
                }

                return true;
            }
        } catch (\Throwable) {
            return false;
        }
        $callback();

        return true;
    }

    /**
     * Whether the callback still waits in the pool for the commit of the open transaction. False after it ran, and
     * after a rollBack() (ExecuteCommitCallbacks::afterRollBack() empties the pool): a callback registered earlier
     * that is neither run nor waiting belongs to a transaction that was rolled back. False when it cannot be read.
     *
     * @param callable $callback
     * @return bool
     */
    public function isWaiting(callable $callback): bool
    {
        try {
            $key = spl_object_hash($this->resource->getConnection());
            $pool = self::readPool();
            if ($pool !== null) {
                return $this->isWaitingIn($pool, $key, $callback);
            }
            $waiting = CallbackPool::get($key);
            foreach ($waiting as $registered) {
                CallbackPool::attach($key, $registered);
            }

            return in_array($callback, $waiting, true);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Run $work with the session lock wait timeout of the default connection lowered to $seconds (never raised),
     * then restore the previous value, also when $work throws. Only outside a transaction (the post-commit
     * invalidation runs at level 0); inside one, or when the variable cannot be read or set, $work runs unchanged.
     * innodb_lock_wait_timeout is a session variable in MySQL and MariaDB alike.
     *
     * @param int $seconds
     * @param callable $work
     * @return mixed What $work returned
     * @throws \Throwable What $work threw
     */
    public function withLockWaitTimeout(int $seconds, callable $work): mixed
    {
        $connection = null;
        $previous = null;
        try {
            $connection = $this->resource->getConnection();
            if ((int)$connection->getTransactionLevel() === 0) {
                $current = (int)$connection->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
                if ($current > $seconds) {
                    $connection->query('SET SESSION innodb_lock_wait_timeout = ' . max(1, $seconds));
                    $previous = $current;
                }
            }
        } catch (\Throwable) {
            $previous = null;
        }
        try {
            return $work();
        } finally {
            if ($previous !== null && $connection !== null) {
                try {
                    $connection->query('SET SESSION innodb_lock_wait_timeout = ' . $previous);
                } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- restore is best-effort
                    // The connection is gone: a new one starts with the server default again.
                }
            }
        }
    }

    /**
     * A deadlock or lock wait timeout: MySQL rolled the transaction (or the statement) back, the statement did not
     * happen; running it again may succeed (StaleMarker retries its post-commit invalidation, saveSubmitted() its own
     * transaction once).
     *
     * @param \Throwable $e
     * @return bool
     */
    public function isLockConflict(\Throwable $e): bool
    {
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof DeadlockException || $error instanceof LockWaitException) {
                return true;
            }
            if ($error instanceof \PDOException) {
                $info = is_array($error->errorInfo) ? $error->errorInfo : [];
                if (($info[0] ?? null) === '40001' || (string)$error->getCode() === '40001'
                    || in_array((int)($info[1] ?? 0), self::LOCK_ERRORS, true)
                ) {
                    return true;
                }
            }
            $pattern = '/SQLSTATE\[40001\]|\b1213\b.*Deadlock|\b1205\b.*Lock wait timeout/i';
            if (preg_match($pattern, $error->getMessage())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the callback is still waiting in the given pool under the given key.
     *
     * @param array<string,array<int,mixed>> $pool
     * @param string $key
     * @param callable $callback
     * @return bool
     */
    private function isWaitingIn(array $pool, string $key, callable $callback): bool
    {
        if (!is_object($callback)) {
            return in_array($callback, $pool[$key] ?? [], true);
        }
        $position = $this->positions[spl_object_id($callback)] ?? null;

        return $position !== null && $position[0] === $key && ($pool[$key][$position[1]] ?? null) === $callback;
    }

    /**
     * Fallback when the pool cannot be read: take the waiting callbacks and put them back in order. O(n).
     *
     * @param string $key
     * @param callable $callback
     * @return void
     */
    private function registerByDraining(string $key, callable $callback): void
    {
        $waiting = CallbackPool::get($key);
        foreach ($waiting as $registered) {
            CallbackPool::attach($key, $registered);
        }
        if (!in_array($callback, $waiting, true)) {
            CallbackPool::attach($key, $callback);
        }
    }

    /**
     * The whole pool without emptying it (copy-on-write: no copy is made), null when it cannot be read.
     *
     * @return array<string, array<int, mixed>>|null
     */
    private static function readPool( // phpcs:ignore Magento2.Functions.StaticFunction -- reads the static CallbackPool
    ): ?array {
        if (self::$poolProperty === null) {
            try {
                $property = new \ReflectionProperty(CallbackPool::class, 'commitCallbacks');
                self::$poolProperty = $property->isStatic() ? $property : false;
            } catch (\Throwable) {
                self::$poolProperty = false;
            }
        }
        if (self::$poolProperty === false) {
            return null;
        }
        $pool = self::$poolProperty->getValue();

        return is_array($pool) ? $pool : null;
    }
}
