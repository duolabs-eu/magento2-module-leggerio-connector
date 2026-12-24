<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;

/**
 * Page state of origin delivery: tables greenlight_page and greenlight_page_tag.
 *
 * States: pending (URL known, not sent yet; or sent, but the service did not confirm it: timeout, 5xx, 429, 402 — the
 * row keeps its source hash and a result may still arrive), submitted, ready, failed, stale (content changed, a new
 * copy is needed).
 * Rows seeded from sitemaps do not know their page cache identifier yet; they get a placeholder ref
 * "url_<sha1(url)>" that is replaced by the real row as soon as the page is rendered and submitted.
 *
 * Invalidation generation: every invalidation (entity tags, purge, full flush) raises the "generation" of the
 * affected rows before their copies are deleted. A pulled result is stored only under a row lock that still shows
 * the generation read before the result was processed (claimResult()), so a result computed from HTML older than an
 * invalidation can never be stored or move the page to "ready" after that invalidation.
 */
class PageRepository
{
    public const TABLE = 'greenlight_page';
    public const TAG_TABLE = 'greenlight_page_tag';

    public const STATE_PENDING = 'pending';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_READY = 'ready';
    public const STATE_FAILED = 'failed';
    public const STATE_STALE = 'stale';
    /**
     * 0.8.6: the shop answers 404 / 410 for the page (a CMS page switched off, a product removed): not an error and
     * no copy. Requested again after GONE_RECHECK_SECONDS or after an invalidation of the page (it turns "stale");
     * back to the normal states when the shop answers 200 again.
     */
    public const STATE_GONE = 'gone';
    public const GONE_RECHECK_SECONDS = 7 * 86400;
    public const STATES = [
        self::STATE_PENDING,
        self::STATE_SUBMITTED,
        self::STATE_READY,
        self::STATE_FAILED,
        self::STATE_STALE,
        self::STATE_GONE,
    ];

    public const PAGE_TYPES = ['home', 'category', 'cms', 'product', 'other'];

    public const PLACEHOLDER_PREFIX = 'url_';
    public const MAX_URL_LENGTH = 2048;
    private const CHUNK = 500;
    /** Warm-up order: FIELD() is 4 for home ... 1 for product, 0 for other / unknown. */
    private const WARM_ORDER = "FIELD(page_type, 'product', 'cms', 'category', 'home') DESC";
    /**
     * A row whose updated_at lies in the future waits for its warm-up back-off (deferWarmup()); the warm-up neither
     * selects nor counts it until then. Any other change of the row (stale, submitted, ...) sets updated_at to now
     * (ON UPDATE CURRENT_TIMESTAMP) and ends the back-off.
     */
    private const WARM_DUE = 'updated_at <= CURRENT_TIMESTAMP';
    /** Pause before the one retry of a saveSubmitted() transaction lost to a lock conflict. */
    public const RETRY_BACKOFF_MS = 50;

    /** writeSubmitted(): nothing written / an existing row written / the row inserted fresh (new ref). */
    private const WRITE_NONE = 0;
    private const WRITE_EXISTING = 1;
    private const WRITE_INSERTED = 2;

    /** @var AfterCommit Lock conflict detection (isLockConflict()) */
    private readonly AfterCommit $transaction;
    /** @var \Closure(int): void Pause in milliseconds before the retry */
    private readonly \Closure $sleep;

    /**
     * @param ResourceConnection $resource
     * @param AfterCommit|null $transaction Null: one is built on $resource (stateless)
     * @param \Closure|null $sleep fn(int $milliseconds): void; null: usleep() (tests pass a recorder)
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        ?AfterCommit $transaction = null,
        ?\Closure $sleep = null
    ) {
        $this->transaction = $transaction ?? new AfterCommit($resource);
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * Ref of the sitemap placeholder row of a URL.
     *
     * @param string $url
     * @return string
     */
    public function placeholderRef(string $url): string
    {
        return self::PLACEHOLDER_PREFIX . sha1($url);
    }

    /**
     * SQL condition: the row's URL has a query.
     *
     * SQL: the row's URL has a query. CHAR(63) is "?": a literal question mark in a condition would be taken for a
     * bind placeholder by Magento's Select::where().
     *
     * @param string $table Table name or alias to qualify the column with; '' for none
     * @return string
     */
    public static function hasQuerySql( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $table = ''
    ): string {
        return sprintf('INSTR(%surl, CHAR(63)) > 0', $table === '' ? '' : $table . '.');
    }

    /**
     * SQL: the row is a sitemap placeholder (ref url_<sha1>).
     *
     * @param string $table As for hasQuerySql()
     * @return string
     */
    public static function isPlaceholderSql( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $table = ''
    ): string {
        return sprintf(
            "SUBSTR(%sref, 1, %d) = '%s'",
            $table === '' ? '' : $table . '.',
            strlen(self::PLACEHOLDER_PREFIX),
            self::PLACEHOLDER_PREFIX
        );
    }

    /**
     * Value of the path_hash column: SHA-1 of the URL without scheme, query and fragment.
     *
     * Value of the path_hash column: SHA-1 of the URL without scheme, query and fragment (shop.test/c.html), so all
     * query variants of a path share it (variant cap, countQueryVariants()).
     *
     * @param string $url
     * @return string
     */
    public static function pathHash( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url
    ): string {
        $url = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', trim($url));
        $cut = strcspn($url, '?#');

        return sha1(substr($url, 0, $cut));
    }

    /**
     * Rows with a query (HAS_QUERY_SQL) under the path of $url, sitemap placeholders included; one index range read
     * (GREENLIGHT_PAGE_PATH_HASH). Rows written before 0.4.3 have no path_hash and are not counted.
     *
     * With $seenSince only the rows the cleanup keeps (PageCleaner) are counted: sitemap placeholders and rows a
     * visitor (last_seen_at), else any submission (submitted_at), touched since then. A variant nobody asked for within
     * the cleanup age is already junk; counting it until the cleanup reaches it would let it hold a slot that a real
     * variant needs. The table may then hold more variants of a path than the cap for a while,
     * at most until the next cleanup runs.
     *
     * @param string $url
     * @param int|null $seenSince Unix time; null: every row counts
     * @return int
     */
    public function countQueryVariants(string $url, ?int $seenSince = null): int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['cnt' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('path_hash = ?', self::pathHash($this->cutUrl($url)))
            ->where(self::hasQuerySql());
        if ($seenSince !== null) {
            $select->where(sprintf(
                "%s OR COALESCE(last_seen_at, submitted_at) >= '%s'",
                self::isPlaceholderSql(),
                $this->date($seenSince)
            ));
        }

        return (int)$connection->fetchOne($select);
    }

    /**
     * Whether the ref is a sitemap placeholder.
     *
     * @param string $ref
     * @return bool
     */
    public function isPlaceholder(string $ref): bool
    {
        return str_starts_with($ref, self::PLACEHOLDER_PREFIX);
    }

    /**
     * Page row by ref, or null.
     *
     * @param string $ref
     * @return array<string, mixed>|null Normalized row (timestamps as unix seconds, devices_ready as list)
     */
    public function get(string $ref): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('ref = ?', $ref)
            ->limit(1);
        $row = $connection->fetchRow($select);

        return is_array($row) && $row !== [] ? $this->normalize($row) : null;
    }

    /**
     * Generation of the page row, or null when there is no row.
     *
     * Generation of the page row only: one primary-key read of one column (origin delivery reads it on a page
     * cache miss before Magento renders the page, see RenderGeneration).
     *
     * @param string $ref
     * @return int|null Null when the page has no row
     */
    public function getGeneration(string $ref): ?int
    {
        $connection = $this->connection();
        $generation = $connection->fetchOne(
            $connection->select()->from($this->table(self::TABLE), ['generation'])->where('ref = ?', $ref)->limit(1)
        );

        return $generation === false || $generation === null ? null : (int)$generation;
    }

    /**
     * Cache tags of the page.
     *
     * @param string $ref
     * @return string[]
     */
    public function getTags(string $ref): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TAG_TABLE), ['tag'])
            ->where('ref = ?', $ref);

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * Record a page sent to the service: state "submitted", new source hash and tags.
     *
     * Page sent to the service: state "submitted", new source hash and tags; replaces the sitemap placeholder of
     * its URL when the page was rendered for that URL itself ($replacePlaceholder).
     *
     * @param string $ref
     * @param string $url
     * @param int|null $storeId
     * @param string $sourceHash
     * @param string[] $tags Empty: unknown (page cache hit), the stored tags are kept
     * @param bool $warmable
     * @param int $now
     * @param string|null $pageType home|category|product|cms|other; null keeps the stored value
     * @param string|null $template Layout template signature; null keeps the stored value
     * @param string|null $assetVersion Static content version of the submitted HTML (copies inherit it)
     * @param bool $replacePlaceholder false: $url is the cleaned URL of another request (campaign parameters
     *                                 removed); the clean page's placeholder stays for the warm-up
     * @param int|false|null $generation Generation of the row read when the decision to send was made: the
     *                                   row is written only while it still has it (UPDATE ...
     *                                   WHERE generation = ?), so a render decided before an invalidation cannot
     *                                   overwrite the "stale" state with its older HTML at shutdown. null: there was
     *                                   no row, it is inserted only while still absent. false: unconditional
     *                                   (no decision was read; tests, tools)
     * @param bool $seen The submission was caused by a visitor request (not the warm-up or greenlight:submit): sets
     *                   last_seen_at, which keeps a row with a query in the warm-up and out of the cleanup
     * @param string|null $configFingerprint Config::getDeliveryFingerprint() of the process that sends the page;
     *                                       always replaced (PageSubmitter::decide(), ResultsPuller compare it)
     * @param ?string $cspHash
     * @param string|null $normHash HtmlNormalizer::hash() of the HTML sent (0.9.0, parked results)
     * @return bool False when the row changed meanwhile and nothing was written (no row, tags or placeholder change)
     * @throws \Throwable A failed write (deadlock victim, ...); the transaction is rolled back, nothing was changed
     * Lock conflicts: the invalidation of a committed entity change (StaleMarker, right after the
     * commit: CopyRepository::deleteByTags() is a locking join and DELETE JOIN over the tag index) and this
     * transaction (the page row X lock, then tag inserts) can still deadlock. InnoDB rolls back the smaller one; a
     * deadlock or lock wait timeout (isLockConflict()) is therefore retried here ONCE, after RETRY_BACKOFF_MS, with
     * the whole transaction run again. Only when saveSubmitted() opened the outermost transaction (level 0 at entry):
     * nested in a caller's transaction, MySQL has rolled back the caller's work too, so the error is rethrown to its
     * owner at once. A second failure propagates as before (submit() logs it). When the invalidation is the victim it
     * retries on its own (StaleMarker); the entity save itself never runs a statement on these tables. The lock
     * behaviour (gap locks, victim choice) is verified by tests/integration, not by the unit tests.
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function saveSubmitted(
        string $ref,
        string $url,
        ?int $storeId,
        string $sourceHash,
        array $tags,
        bool $warmable,
        int $now,
        ?string $pageType = null,
        ?string $template = null,
        ?string $assetVersion = null,
        bool $replacePlaceholder = true,
        int|false|null $generation = false,
        bool $seen = false,
        ?string $configFingerprint = null,
        ?string $cspHash = null,
        ?string $normHash = null
    ): bool {
        $connection = $this->connection();
        $url = $this->cutUrl($url);
        $data = [
            'ref' => $ref,
            'url' => $url,
            'path_hash' => self::pathHash($url),
            'store_id' => $storeId,
            'source_hash' => $sourceHash,
            'state' => self::STATE_SUBMITTED,
            'devices_ready' => '',
            'warmable' => $warmable ? 1 : 0,
            'submitted_at' => $this->date($now),
            'failed_at' => null,
            // 0.8.1: a submission ends a run of feedback-less warm-ups (Warmer, recordWarmMiss()).
            'warm_misses' => 0,
            // 0.9.4: rendered again, the page is no longer ahead of the others (warmFirstByTags()).
            'warm_first' => 0,
        ];
        $update = [
            'url', 'path_hash', 'store_id', 'source_hash', 'state', 'devices_ready', 'warmable', 'submitted_at',
            'failed_at', 'warm_misses', 'warm_first',
        ];
        if ($seen) {
            $data['last_seen_at'] = $this->date($now);
            $update[] = 'last_seen_at';
        }
        foreach (['page_type' => $pageType, 'template' => $template] as $column => $value) {
            if ($value !== null) {
                $data[$column] = $value;
                $update[] = $column;
            }
        }
        // Always replaced: a copy must never inherit the static version of an earlier submission.
        $data['asset_version'] = $assetVersion;
        $update[] = 'asset_version';
        $data['config_fingerprint'] = $configFingerprint;
        $update[] = 'config_fingerprint';
        // 0.9.0: always replaced, like the source hash it belongs to (a parked result is matched against it).
        $data['norm_hash'] = $normHash;
        $update[] = 'norm_hash';
        // Kept when the submission carried no policy (not known), so that the next known one is compared with the
        // last known policy.
        if ($cspHash !== null) {
            $data['csp_hash'] = $cspHash;
            $update[] = 'csp_hash';
        }

        $outermost = $this->transactionLevel($connection) === 0;
        try {
            return $this->submitTransaction($data, $update, $tags, $url, $replacePlaceholder, $generation);
        } catch (\Throwable $e) {
            if (!$outermost || !$this->transaction->isLockConflict($e)) {
                throw $e;
            }
        }
        ($this->sleep)(self::RETRY_BACKOFF_MS);

        return $this->submitTransaction($data, $update, $tags, $url, $replacePlaceholder, $generation);
    }

    /**
     * One run of the saveSubmitted() transaction.
     *
     * @param array<string,mixed> $data Full row, "ref" included
     * @param string[] $update Columns replaced on an existing row
     * @param string[] $tags
     * @param string $url Cut URL
     * @param bool $replacePlaceholder
     * @param int|false|null $generation
     * @return bool Whether the row was written
     * @throws \Throwable Rolled back
     */
    private function submitTransaction(
        array $data,
        array $update,
        array $tags,
        string $url,
        bool $replacePlaceholder,
        int|false|null $generation
    ): bool {
        $connection = $this->connection();
        $ref = (string)$data['ref'];
        // Row, tags and placeholder in ONE transaction: the tag DELETE of replaceTags() is never committed without
        // the new tags (a failed INSERT, e.g. the deadlock victim against an entity save, rolls it back and the
        // stored tags stay), and the row is never left half-written. Called inside an open transaction the
        // adapter nests: everything commits with the outer transaction, and a rollback here makes the outer
        // commit fail (Magento's "rolled back transaction has not been completed correctly").
        $connection->beginTransaction();
        try {
            $written = $this->writeSubmitted($data, $update, $generation);
            if ($written === self::WRITE_NONE) {
                $connection->commit();

                return false;
            }
            // An empty list means "unknown", not "no tags": outside developer mode the built-in page cache Kernel
            // removes X-Magento-Tags before storing the entry, so a page submitted from a cache hit carries none (a
            // real render always carries at least one, e.g. FPC). Replacing would delete the stored tags and entity
            // changes would no longer find the page. Sitemap placeholders never have tags, so
            // the placeholder row deleted below carries none to move.
            if ($this->hasTags($tags)) {
                $this->replaceTags($ref, $tags, $written === self::WRITE_EXISTING);
            }

            $placeholder = $this->placeholderRef($url);
            if ($replacePlaceholder && $placeholder !== $ref) {
                $connection->delete($this->table(self::TABLE), ['ref = ?' => $placeholder]);
            }
            $connection->commit();

            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Transaction level of the connection (-1 when it cannot be read).
     *
     * @param AdapterInterface $connection
     * @return int -1 when the level cannot be read (treated as nested: no retry)
     */
    private function transactionLevel(AdapterInterface $connection): int
    {
        try {
            return (int)$connection->getTransactionLevel();
        } catch (\Throwable) {
            return -1;
        }
    }

    /**
     * The row part of saveSubmitted(), guarded by the generation of the decision.
     *
     * @param array<string,mixed> $data Full row, "ref" included
     * @param string[] $update Columns replaced on an existing row
     * @param int|false|null $generation See saveSubmitted()
     * @return int WRITE_NONE, WRITE_EXISTING (or not known to be new) or WRITE_INSERTED (plain INSERT of a new ref)
     */
    private function writeSubmitted(array $data, array $update, int|false|null $generation): int
    {
        $connection = $this->connection();
        $table = $this->table(self::TABLE);
        if ($generation === false) {
            // The row may or may not have existed (the affected-row count is not relied on: it depends on
            // CLIENT_FOUND_ROWS), so its tags are replaced as for an existing row.
            $connection->insertOnDuplicate($table, $data, $update);

            return self::WRITE_EXISTING;
        }
        if ($generation === null) {
            // No row when the decision was made: insert only while there still is none. A row created meanwhile
            // belongs to another render of the page; it is left as that one wrote it (duplicate key: outdated
            // render). A plain INSERT, not INSERT IGNORE: any other error (deadlock, data too long, ...) is not
            // turned into a warning and a silent "not written", it propagates and submit() logs it.
            try {
                $connection->insertArray($table, array_keys($data), [array_values($data)]);
            } catch (\Throwable $e) {
                if ($this->isDuplicateKey($e)) {
                    return self::WRITE_NONE;
                }
                throw $e;
            }

            return self::WRITE_INSERTED;
        }
        $set = array_intersect_key($data, array_flip($update));
        $changed = $connection->update($table, $set, ['ref = ?' => $data['ref'], 'generation = ?' => $generation]);
        if ($changed > 0) {
            return self::WRITE_EXISTING;
        }
        // MySQL counts changed rows, not matched ones: a row already holding exactly these values still matched.
        // The generation only ever grows, so reading it unchanged now means it was unchanged at the UPDATE.
        $current = $connection->fetchOne(
            $connection->select()->from($table, ['generation'])->where('ref = ?', $data['ref'])->limit(1)
        );

        return $current !== false && $current !== null && (int)$current === $generation
            ? self::WRITE_EXISTING
            : self::WRITE_NONE;
    }

    /**
     * A copy for one device was stored.
     *
     * @param string $ref
     * @param string $device
     * @param int $now
     * @param bool $setReady Move the page to "ready" (false keeps a "stale" page stale)
     * @param array<string,mixed>|null $current The row as locked by claimResult(); null reads it
     * @return void
     */
    public function markDeviceReady(string $ref, string $device, int $now, bool $setReady, ?array $current = null): void
    {
        $row = $current ?? $this->get($ref);
        if ($row === null) {
            return;
        }
        $devices = $row['devices_ready'];
        if (!in_array($device, $devices, true)) {
            $devices[] = $device;
        }
        sort($devices);
        $data = ['devices_ready' => implode(',', $devices), 'ready_at' => $this->date($now)];
        if ($setReady) {
            $data['state'] = self::STATE_READY;
            $data['failed_at'] = null;
        }
        $this->update($ref, $data);
    }

    /**
     * The submission was refused (4xx) or answered with a foreign source hash: "failed", but only while the row is
     * still the one the submission left (state "submitted", same source hash). An invalidation that made it "stale"
     * meanwhile, or a newer submission, wins; see markPending().
     *
     * @param string $ref
     * @param int $now
     * @param string $sourceHash Hash saved by saveSubmitted() for this submission
     * @return bool Whether the row was changed
     */
    public function markFailed(string $ref, int $now, string $sourceHash): bool
    {
        return $this->updateSubmitted(
            $ref,
            $sourceHash,
            ['state' => self::STATE_FAILED, 'failed_at' => $this->date($now), 'warm_first' => 0]
        );
    }

    /**
     * Mark the row failed unless an invalidation raised its generation since it was read.
     *
     * The warm-up got no copy for the row (HTTP error, page too large): "failed", but only while no invalidation
     * raised the generation since the row was read (fetchWarmBatch()); a "stale" state set meanwhile must survive.
     *
     * @param string $ref
     * @param int $now
     * @param int $generation Generation of the row as read before the warm-up request
     * @return bool Whether the row was changed
     */
    public function markFailedAtGeneration(string $ref, int $now, int $generation): bool
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['state' => self::STATE_FAILED, 'failed_at' => $this->date($now), 'warm_first' => 0],
            ['ref = ?' => $ref, 'generation = ?' => $generation]
        ) > 0;
    }

    /**
     * The warm-up got 404 / 410 for the row (0.8.6): "gone", and out of the warm-up for GONE_RECHECK_SECONDS
     * (updated_at in the future, as deferWarmup()). failed_at holds since when the page is gone: set when the row
     * turns gone, kept by every recheck, so PageCleaner removes a row gone for longer than the cleanup age (updated_at
     * moves with every recheck and cannot age it). Guarded like markFailedAtGeneration().
     *
     * @param string $ref
     * @param int $now
     * @param int $generation Generation of the row as read before the warm-up request
     * @return bool Whether the row was changed
     */
    public function markGoneAtGeneration(string $ref, int $now, int $generation): bool
    {
        $connection = $this->connection();

        return $connection->update(
            $this->table(self::TABLE),
            [
                // Before "state": MySQL assigns left to right, so this still sees the old state.
                'failed_at' => new \Zend_Db_Expr($connection->quoteInto(
                    sprintf("CASE WHEN state = '%s' THEN failed_at ELSE ? END", self::STATE_GONE),
                    $this->date($now)
                )),
                'state' => self::STATE_GONE,
                'updated_at' => new \Zend_Db_Expr(
                    sprintf('CURRENT_TIMESTAMP + INTERVAL %d SECOND', self::GONE_RECHECK_SECONDS)
                ),
                'warm_first' => 0,
            ],
            ['ref = ?' => $ref, 'generation = ?' => $generation]
        ) > 0;
    }

    /**
     * A "gone" row answered 200 again (0.8.6): pending, so the warm-up treats it as any page that needs a copy.
     *
     * @param string $ref
     * @return bool Whether the row was changed
     */
    public function markPendingFromGone(string $ref): bool
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['state' => self::STATE_PENDING, 'failed_at' => null],
            ['ref = ?' => $ref, 'state = ?' => self::STATE_GONE]
        ) > 0;
    }

    /**
     * Mark the row failed only while it still describes the submission the result answers.
     *
     * A failed result, recorded only while the row still describes the submission it answers (same source hash and
     * invalidation generation, not stale): a failure must never overwrite a "stale" state set meanwhile.
     *
     * @param string $ref
     * @param int $now
     * @param string $sourceHash
     * @param int $generation
     * @return bool Whether the row was changed
     */
    public function markFailedIfCurrent(string $ref, int $now, string $sourceHash, int $generation): bool
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['state' => self::STATE_FAILED, 'failed_at' => $this->date($now), 'warm_first' => 0],
            [
                'ref = ?' => $ref,
                'source_hash = ?' => $sourceHash,
                'generation = ?' => $generation,
                'state <> ?' => self::STATE_STALE,
            ]
        ) > 0;
    }

    /**
     * Store a pulled result atomically against invalidations.
     *
     * Opens a transaction and locks the row (SELECT ... FOR UPDATE). The writer runs only when the row still has the
     * source hash and generation the result was checked against and is not "stale"; it is committed together with
     * the row. An invalidation raises the generation first (invalidateBy*(), bumpAllGenerations()), which waits for
     * this lock, and only then deletes copies: either the copy is stored before and deleted by the invalidation, or
     * the claim fails.
     * Must not run inside an outer transaction: Magento's adapter would defer the commit and the lock to it.
     *
     * @param string $ref
     * @param string $sourceHash
     * @param int $generation Generation of the row read before the result was processed
     * @param callable $write Receives the locked, normalized row: callable(array<string, mixed>): void
     * @return bool False when the result is outdated and nothing was written
     * @throws \Throwable Whatever the writer throws (the transaction is rolled back)
     */
    public function claimResult(string $ref, string $sourceHash, int $generation, callable $write): bool
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $select = $connection->select()
                ->from($this->table(self::TABLE))
                ->where('ref = ?', $ref)
                ->limit(1)
                ->forUpdate(true);
            $raw = $connection->fetchRow($select);
            $row = is_array($raw) && $raw !== [] ? $this->normalize($raw) : null;
            if ($row === null || $row['source_hash'] !== $sourceHash || $row['generation'] !== $generation
                || $row['state'] === self::STATE_STALE
            ) {
                $connection->rollBack();

                return false;
            }
            $write($row);
            $connection->commit();

            return true;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Invalidation of the pages carrying any of the tags (entity change, purge by tag): results in flight for them
     * are outdated from now on. Call before their copies are deleted. See invalidateByRefs().
     *
     * The tags are found with a plain (non-locking) read. Entity changes call it only after their commit
     * (StaleMarker: never inside the entity save transaction), so the read sees every page whose tags are committed
     * by then. A locking read (SELECT ... FOR UPDATE) was tried and dropped: its next-key locks on the tag index
     * deadlock with the tag INSERT of a storefront submission. Remaining race: a submission that rendered the
     * pre-change data and commits its tags after this read is caught by its generation read before the render
     * (saveSubmitted(..., generation)) when the row existed; a first-time page (no row, no generation) is the
     * documented residual gap (the next change or full flush refreshes it).
     *
     * @param string[] $tags
     * @return int Rows changed
     */
    public function invalidateByTags(array $tags): int
    {
        return $this->invalidateByRefs($this->refsByTags($tags));
    }

    /**
     * Invalidation of pages: ONE statement raises the generation of every row and makes it "stale" (only pending
     * rows never sent stay pending, the rule of markStaleByRefs(), see staleable()). Raising the generation alone is
     * not enough: a result whose processing starts after the raise reads the new generation, and only the "stale"
     * state makes claimResult() reject it. Both changes in the same UPDATE are visible together, never one without
     * the other. For entity changes it runs right after their commit (StaleMarker), never inside the entity save
     * transaction, so a lock conflict here can never roll back an entity save.
     *
     * @param string[] $refs
     * @return int Rows changed
     */
    public function invalidateByRefs(array $refs): int
    {
        $changed = 0;
        foreach (array_chunk(array_values(array_unique($refs)), self::CHUNK) as $chunk) {
            $changed += $this->connection()->update(
                $this->table(self::TABLE),
                ['generation' => $this->nextGeneration(), 'state' => $this->staleIfStaleable()],
                ['ref IN (?)' => $chunk]
            );
        }

        return $changed;
    }

    /**
     * Full flush / purge of everything: every result in flight is outdated. ONE statement raises the generation of
     * every row and makes it "stale" by the rule of every invalidation (staleable(); pending rows never sent stay
     * pending), like invalidateByRefs() for all rows: no moment in which a row has the new generation but is not
     * "stale" yet, which a result processed in between could pass claimResult() with.
     *
     * @return int Rows changed (every row: all get generation + 1)
     */
    public function bumpAllGenerations(): int
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['generation' => $this->nextGeneration(), 'state' => $this->staleIfStaleable()]
        );
    }

    /**
     * Number of rows that stand for a rendered page (sitemap placeholders not counted).
     *
     * Rows that stand for a rendered page (sitemap placeholders "url_..." not counted): the pages a full flush makes
     * to be refreshed.
     *
     * @return int
     */
    public function countPages(): int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['cnt' => new \Zend_Db_Expr('COUNT(*)')])
            ->where(sprintf("SUBSTR(ref, 1, %d) <> '%s'", strlen(self::PLACEHOLDER_PREFIX), self::PLACEHOLDER_PREFIX));

        return (int)$connection->fetchOne($select);
    }

    /**
     * Not sent after all (transient service error): the warm-up or the next render retries.
     *
     * Only while the row is still in the state the submission left it in (state "submitted", same source hash).
     * optimize() can wait for seconds; an entity change in that time makes the row "stale" with a raised generation.
     * Turning it back into "pending" would let the late result of the old HTML pass claimResult() (same hash, the
     * new generation, not stale) and be stored as a current copy. A newer submission (other hash) is left alone too.
     *
     * @param string $ref
     * @param string $sourceHash Hash saved by saveSubmitted() for this submission
     * @return bool Whether the row was changed
     */
    public function markPending(string $ref, string $sourceHash): bool
    {
        return $this->updateSubmitted($ref, $sourceHash, ['state' => self::STATE_PENDING]);
    }

    /**
     * A stale (or pending) page whose content turned out unchanged and whose copy still exists. Only while no
     * invalidation raised the generation since the row was read: a "stale" state set meanwhile (copies deleted)
     * must not turn "ready".
     *
     * @param string $ref
     * @param int $now
     * @param int $generation Generation of the row the decision was based on
     * @return bool Whether the row was changed
     */
    public function markReady(string $ref, int $now, int $generation): bool
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['state' => self::STATE_READY, 'ready_at' => $this->date($now), 'failed_at' => null, 'warm_first' => 0],
            ['ref = ?' => $ref, 'generation = ?' => $generation]
        ) > 0;
    }

    /**
     * Move the row to the end of the warm-up queue.
     *
     * @param string $ref
     * @return void
     */
    public function touch(string $ref): void
    {
        $this->update($ref, ['updated_at' => new \Zend_Db_Expr('CURRENT_TIMESTAMP')]);
    }

    /**
     * Keep the row out of the warm-up for the given number of seconds.
     *
     * Keep the row out of the warm-up for $seconds: its updated_at is set into the future, so fetchWarmBatch() and
     * countWarmQueue() skip it until then; afterwards it is due again, at the end of its type's queue.
     *
     * @param string $ref
     * @param int $seconds
     * @return void
     */
    public function deferWarmup(string $ref, int $seconds): void
    {
        $this->update($ref, [
            'updated_at' => new \Zend_Db_Expr(sprintf('CURRENT_TIMESTAMP + INTERVAL %d SECOND', max(0, $seconds))),
        ]);
    }

    /**
     * A warm-up of a pending / stale row got no feedback (Warmer, behind Varnish): store the count of such warm-ups in
     * a row and keep the row out of the warm-up for $deferSeconds (as deferWarmup()), or, with null, mark it not
     * warmable. Only while the row is still pending or stale: a render that sent the page meanwhile ("submitted",
     * saveSubmitted() resets the count) is left alone.
     *
     * @param string $ref
     * @param int $misses Feedback-less warm-ups in a row, this one included
     * @param int|null $deferSeconds Back-off; null: not warmable
     * @return bool Whether the row was changed
     */
    public function recordWarmMiss(string $ref, int $misses, ?int $deferSeconds): bool
    {
        $data = ['warm_misses' => max(0, min(65535, $misses))];
        if ($deferSeconds === null) {
            $data['warmable'] = 0;
        } else {
            $data['updated_at'] = new \Zend_Db_Expr(
                sprintf('CURRENT_TIMESTAMP + INTERVAL %d SECOND', max(0, $deferSeconds))
            );
        }

        return $this->connection()->update(
            $this->table(self::TABLE),
            $data,
            ['ref = ?' => $ref, 'state IN (?)' => [self::STATE_PENDING, self::STATE_STALE]]
        ) > 0;
    }

    /**
     * The page exists only for a visitor context the anonymous warm-up cannot reproduce.
     *
     * @param string $ref
     * @return void
     */
    public function markNotWarmable(string $ref): void
    {
        $this->update($ref, ['warmable' => 0]);
    }

    /**
     * Delete the page row.
     *
     * @param string $ref
     * @return void
     */
    public function delete(string $ref): void
    {
        $this->connection()->delete($this->table(self::TABLE), ['ref = ?' => $ref]);
    }

    /**
     * Pages carrying any of the tags become "stale" (pending rows never sent stay pending, see staleable()).
     *
     * @param string[] $tags
     * @return int Rows changed
     */
    public function markStaleByTags(array $tags): int
    {
        return $this->markStaleByRefs($this->refsByTags($tags));
    }

    /**
     * 0.9.4: the pages with these tags go to the front of the warm-up queue (fetchWarmBatch()) until the warm-up is done
     * with them (saveSubmitted(), markReady(), the failed and gone marks reset the flag). Used for the pages of products whose price a full reindex changed
     * (PriceReindexScope): their copies were deleted, so they are rebuilt before pages that are only stale.
     *
     * @param string[] $tags
     * @return int Rows changed
     */
    public function warmFirstByTags(array $tags): int
    {
        $changed = 0;
        foreach (array_chunk($this->refsByTags($tags), self::CHUNK) as $chunk) {
            $changed += $this->connection()->update(
                $this->table(self::TABLE),
                // updated_at kept: it orders the queue and holds a warm-up back-off (deferWarmup()).
                ['warm_first' => 1, 'updated_at' => new \Zend_Db_Expr('updated_at')],
                ['ref IN (?)' => $chunk]
            );
        }

        return $changed;
    }

    /**
     * Mark every known page stale (full cache flush or "resubmit_all").
     *
     * Full cache flush / "resubmit_all": every known page becomes "stale" (pending rows never sent stay pending,
     * see staleable()).
     *
     * @return int Rows changed
     */
    public function markAllStale(): int
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['state' => self::STATE_STALE, 'generation' => $this->nextGeneration()],
            [$this->staleable()]
        );
    }

    /**
     * Add URLs not known yet as "pending" placeholders; returns the number added.
     *
     * Add URLs not known yet as "pending" placeholders. Only warmable rows make a URL known: a row the warm-up cannot
     * reach under that URL (a campaign URL's own page, a visitor-context variant) does not stand for the clean page.
     *
     * 0.8.11: $types (url => page type, SeedPriority) is stored with the new rows, and set on a pending row of that
     * URL that has no type yet (seeded by an older version), so the warm-up order (WARM_ORDER) takes them first.
     *
     * @param array<string,int|null> $urls url => store id
     * @param array<string,string> $types url => page type
     * @return int Rows added
     */
    public function seedPending(array $urls, array $types = []): int
    {
        if ($urls === []) {
            return 0;
        }
        $connection = $this->connection();
        $known = [];
        // 0.8.1: a row the warm-up left for lack of feedback (warm_misses > 0, Warmer) is known too: a new placeholder
        // for its URL would be requested (and purged) again after every sitemap import.
        $select = $connection->select()->from($this->table(self::TABLE), ['url'])
            ->where('warmable = 1 OR warm_misses > 0');
        foreach ($connection->fetchCol($select) as $url) {
            $known[(string)$url] = true;
        }
        $rows = [];
        foreach ($urls as $url => $storeId) {
            $type = $types[(string)$url] ?? null;
            $url = $this->cutUrl((string)$url);
            if ($url === '') {
                continue;
            }
            if (isset($known[$url])) {
                if ($type !== null) {
                    $connection->update(
                        $this->table(self::TABLE),
                        ['page_type' => $type],
                        ['url = ?' => $url, 'state = ?' => self::STATE_PENDING, 'page_type IS NULL']
                    );
                }
                continue;
            }
            $known[$url] = true;
            $row = [
                'ref' => $this->placeholderRef($url),
                'url' => $url,
                'path_hash' => self::pathHash($url),
                'store_id' => $storeId,
                'state' => self::STATE_PENDING,
                'warmable' => 1,
            ];
            if ($types !== []) {
                $row['page_type'] = $type;
            }
            $rows[] = $row;
        }
        $added = 0;
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $added += (int)$connection->insertOnDuplicate($this->table(self::TABLE), $chunk, ['url']);
        }

        return min($added, count($rows));
    }

    /**
     * Pending rows that already have a page type: the ones SeedPriority typed at seed time (0.8.11, Warmer's first
     * run of a warm-up takes them all).
     *
     * @return int
     */
    public function countTypedPending(): int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), [new \Zend_Db_Expr('COUNT(*)')])
            ->where('state = ?', self::STATE_PENDING)
            ->where('warmable = ?', 1)
            ->where('page_type IS NOT NULL');

        return (int)$connection->fetchOne($select);
    }

    /**
     * "pending" rows, plus "stale" rows when requested; only rows the anonymous warm-up can reach and not waiting for
     * a back-off (deferWarmup()). Order: home page,
     * categories, CMS pages, products, then pages of unknown type (sitemap URLs not rendered yet); oldest first
     * within a type. After a full cache flush the stale copies are refreshed in this order, a batch per run.
     *
     * Rows with a query (?p=2) are warmed only while a visitor caused a submission of them since $seenSince
     * (last_seen_at, see querySeenCondition()); sitemap placeholders are always warmed.
     *
     * @param int $limit
     * @param bool $includeStale
     * @param int|null $seenSince Unix time; null: no such filter
     * @return array<int, array<string, mixed>>
     */
    public function fetchWarmBatch(int $limit, bool $includeStale, ?int $seenSince = null): array
    {
        if ($limit <= 0) {
            return [];
        }
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('state IN (?)', $this->warmStates($includeStale))
            ->where('warmable = ?', 1)
            ->where(self::WARM_DUE)
            ->order('warm_first DESC') // 0.9.4: products whose price a reindex changed (warmFirstByTags())
            ->order(new \Zend_Db_Expr(self::WARM_ORDER))
            ->order('updated_at ASC')
            ->limit($limit);
        if ($seenSince !== null) {
            $select->where($this->querySeenCondition($seenSince));
        }

        return array_map(fn (array $row): array => $this->normalize($row), $connection->fetchAll($select));
    }

    /**
     * Refs of the rows with exactly this URL (one per visitor context: customer group, currency, ...).
     *
     * @param string $url
     * @return string[]
     */
    public function findRefsByUrl(string $url): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['ref'])
            ->where('url = ?', $this->cutUrl($url));

        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * Pages become "stale" (pending rows never sent stay pending, see staleable()).
     *
     * @param string[] $refs
     * @return int Rows changed
     */
    public function markStaleByRefs(array $refs): int
    {
        $changed = 0;
        foreach (array_chunk(array_values(array_unique($refs)), self::CHUNK) as $chunk) {
            $changed += $this->connection()->update(
                $this->table(self::TABLE),
                ['state' => self::STATE_STALE, 'generation' => $this->nextGeneration()],
                ['ref IN (?)' => $chunk, $this->staleable()]
            );
        }

        return $changed;
    }

    /**
     * Rows the warm-up still has to request; rows waiting for their back-off (deferWarmup()) are not counted, so a
     * warm-up run can finish while they wait. Rows due within $dueWithin seconds are counted (0.8.1: the short first
     * step of Warmer's no-feedback back-off, after which the purged page is rendered by the next run).
     *
     * @param bool $includeStale
     * @param int|null $seenSince As for fetchWarmBatch()
     * @param int $dueWithin Seconds; 0: due now
     * @return int
     */
    public function countWarmQueue(bool $includeStale, ?int $seenSince = null, int $dueWithin = 0): int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['cnt' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('state IN (?)', $this->warmStates($includeStale))
            ->where('warmable = ?', 1)
            ->where($dueWithin > 0
                ? sprintf('updated_at <= CURRENT_TIMESTAMP + INTERVAL %d SECOND', $dueWithin)
                : self::WARM_DUE);
        if ($seenSince !== null) {
            $select->where($this->querySeenCondition($seenSince));
        }

        return (int)$connection->fetchOne($select);
    }

    /**
     * Number of page rows per state.
     *
     * @return array<string, int> Every state, zero when absent
     */
    public function countByState(): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['state', 'cnt' => new \Zend_Db_Expr('COUNT(*)')])
            ->group('state');
        $counts = array_fill_keys(self::STATES, 0);
        foreach ($connection->fetchPairs($select) as $state => $count) {
            if (isset($counts[$state])) {
                $counts[$state] = (int)$count;
            }
        }

        return $counts;
    }

    /**
     * Update columns of the page row.
     *
     * @param string $ref
     * @param array<string,mixed> $data
     * @return void
     */
    private function update(string $ref, array $data): void
    {
        $this->connection()->update($this->table(self::TABLE), $data, ['ref = ?' => $ref]);
    }

    /**
     * Update the row only while it is still "submitted" with this source hash (the outcome of that submission).
     *
     * @param string $ref
     * @param string $sourceHash
     * @param array<string,mixed> $data
     * @return bool Whether the row was changed
     */
    private function updateSubmitted(string $ref, string $sourceHash, array $data): bool
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            $data,
            ['ref = ?' => $ref, 'state = ?' => self::STATE_SUBMITTED, 'source_hash = ?' => $sourceHash]
        ) > 0;
    }

    /**
     * Whether the list holds at least one non-empty tag.
     *
     * @param array<int|string,mixed> $tags
     * @return bool At least one usable tag
     */
    private function hasTags(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (is_string($tag) && $tag !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace the stored tags of a page (inside the saveSubmitted() transaction).
     *
     * Part of the saveSubmitted() transaction. The tags are inserted in sorted order, so concurrent submissions take
     * their locks on the tag index in the same order.
     *
     * No DELETE after a fresh INSERT of the page row: a DELETE ... WHERE ref = ? for a ref with no
     * tag rows takes a gap lock on the primary key that is held until the commit, and two first-time submissions
     * whose refs fall into the same gap (cold start, warm-up) then deadlock on each other's tag inserts. A new ref
     * has no tag rows to delete: greenlight_page_tag.ref references greenlight_page.ref ON DELETE CASCADE
     * (GREENLIGHT_PAGE_TAG_REF_GREENLIGHT_PAGE_REF), so no tag row outlives its page row, and the INSERT of the page
     * row succeeded only because none existed.
     *
     * @param string $ref
     * @param string[] $tags
     * @param bool $deleteStored False right after the page row was inserted fresh
     * @return void
     */
    private function replaceTags(string $ref, array $tags, bool $deleteStored): void
    {
        $connection = $this->connection();
        $table = $this->table(self::TAG_TABLE);
        if ($deleteStored) {
            $connection->delete($table, ['ref = ?' => $ref]);
        }
        $values = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && $tag !== '') {
                $values[mb_substr($tag, 0, 255)] = true;
            }
        }
        $values = array_map('strval', array_keys($values));
        sort($values, SORT_STRING);
        $rows = [];
        foreach ($values as $tag) {
            $rows[] = ['ref' => $ref, 'tag' => $tag];
        }
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $connection->insertOnDuplicate($table, $chunk, ['tag']);
        }
    }

    /**
     * Plain read, never a locking one (see invalidateByTags()).
     *
     * @param string[] $tags
     * @return string[] Refs of the pages carrying any of the tags
     */
    private function refsByTags(array $tags): array
    {
        $tags = array_values(array_unique(array_filter($tags, static fn ($t) => is_string($t) && $t !== '')));
        if ($tags === []) {
            return [];
        }
        $connection = $this->connection();
        $refs = [];
        foreach (array_chunk($tags, self::CHUNK) as $chunk) {
            $select = $connection->select()
                ->distinct()
                ->from($this->table(self::TAG_TABLE), ['ref'])
                ->where('tag IN (?)', $chunk);
            foreach ($connection->fetchCol($select) as $ref) {
                $refs[(string)$ref] = true;
            }
        }

        return array_map('strval', array_keys($refs));
    }

    /**
     * Whether the error (or one it wraps) is a duplicate key error.
     *
     * Duplicate key (MySQL 1062, SQLSTATE 23000): Magento's adapter throws DuplicateException; the PDO error is
     * checked too, in case another adapter passes it through.
     *
     * @param \Throwable $e
     * @return bool
     */
    private function isDuplicateKey(\Throwable $e): bool
    {
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof DuplicateException) {
                return true;
            }
            if ($error instanceof \PDOException) {
                $info = is_array($error->errorInfo) ? $error->errorInfo : [];
                if (($info[0] ?? null) === '23000' && (int)($info[1] ?? 0) === 1062) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * SQL expression raising the generation by one.
     *
     * @return \Zend_Db_Expr
     */
    private function nextGeneration(): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr('generation + 1');
    }

    /**
     * Rows an invalidation makes "stale": every row except those already "stale" and "pending" rows never sent (no
     * source hash: sitemap placeholders). A "pending" row WITH a source hash was sent and its submission was not
     * confirmed (PageSubmitter: timeout, 5xx, 429, 402): the service may still deliver its result, and only the
     * "stale" state makes claimResult() reject that result once the generation was raised (the result is processed
     * with the new generation read after the invalidation). Without an invalidation such a row keeps accepting its
     * result: same hash, same generation, the HTML is still the current one.
     *
     * @return string SQL condition
     */
    private function staleable(): string
    {
        return self::staleableCondition();
    }

    /**
     * The staleable() rule as SQL, for statements outside this class (MarkUntaggedPagesStale).
     *
     * @param string $alias Table alias the columns are qualified with; empty: unqualified
     * @return string SQL condition
     */
    public static function staleableCondition( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $alias = ''
    ): string {
        $prefix = $alias === '' ? '' : $alias . '.';

        return sprintf(
            "%1\$sstate <> '%2\$s' AND NOT (%1\$sstate = '%3\$s' AND COALESCE(%1\$ssource_hash, '') = '')",
            $prefix,
            self::STATE_STALE,
            self::STATE_PENDING
        );
    }

    /**
     * New "state" of an invalidated row: "stale" when staleable(), else unchanged.
     *
     * @return \Zend_Db_Expr
     */
    private function staleIfStaleable(): \Zend_Db_Expr
    {
        return new \Zend_Db_Expr(
            sprintf("CASE WHEN %s THEN '%s' ELSE state END", $this->staleable(), self::STATE_STALE)
        );
    }

    /**
     * Warm-up filter of rows with a query: such a row is warmed only when it is a sitemap placeholder
     * or a visitor caused a submission of it since $seenSince. The warm-up's own submissions never set last_seen_at,
     * so it cannot keep a query variant alive that visitors stopped asking for; rows from before 0.4.3 (NULL) are
     * not warmed and are removed by the cleanup after the cleanup age (PageCleaner).
     *
     * @param int $seenSince
     * @return string
     */
    private function querySeenCondition(int $seenSince): string
    {
        return sprintf(
            "NOT (%s) OR %s OR last_seen_at >= '%s'",
            self::hasQuerySql(),
            self::isPlaceholderSql(),
            $this->date($seenSince)
        );
    }

    /**
     * States the warm-up picks rows from.
     *
     * @param bool $includeStale
     * @return string[]
     */
    private function warmStates(bool $includeStale): array
    {
        // "gone" rows come back only once their recheck time has passed (WARM_DUE).
        return $includeStale
            ? [self::STATE_PENDING, self::STATE_STALE, self::STATE_GONE]
            : [self::STATE_PENDING, self::STATE_GONE];
    }

    /**
     * Normalize a raw greenlight_page row read elsewhere into the shape get() returns.
     *
     * @param array<string,mixed> $row Raw greenlight_page row
     * @return array<string, mixed>
     */
    public function normalizeRow(array $row): array
    {
        return $this->normalize($row);
    }

    /**
     * Normalize a raw page row (types, timestamps, device list).
     *
     * @param array<string,mixed> $row
     * @return array<string, mixed>
     */
    private function normalize(array $row): array
    {
        $devices = trim((string)($row['devices_ready'] ?? ''));

        return [
            'ref' => (string)$row['ref'],
            'url' => (string)($row['url'] ?? ''),
            'store_id' => isset($row['store_id']) ? (int)$row['store_id'] : null,
            'source_hash' => isset($row['source_hash']) && $row['source_hash'] !== ''
                ? (string)$row['source_hash'] : null,
            'state' => (string)($row['state'] ?? self::STATE_PENDING),
            'devices_ready' => $devices === '' ? [] : explode(',', $devices),
            'warmable' => !isset($row['warmable']) || (int)$row['warmable'] === 1,
            'submitted_at' => $this->timestamp($row['submitted_at'] ?? null),
            'ready_at' => $this->timestamp($row['ready_at'] ?? null),
            'failed_at' => $this->timestamp($row['failed_at'] ?? null),
            'updated_at' => $this->timestamp($row['updated_at'] ?? null),
            'page_type' => $this->optionalString($row['page_type'] ?? null),
            'template' => $this->optionalString($row['template'] ?? null),
            'asset_version' => $this->optionalString($row['asset_version'] ?? null),
            'generation' => (int)($row['generation'] ?? 0),
            'config_fingerprint' => $this->optionalString($row['config_fingerprint'] ?? null),
            'csp_hash' => $this->optionalString($row['csp_hash'] ?? null),
            'warm_misses' => (int)($row['warm_misses'] ?? 0),
            'norm_hash' => $this->optionalString($row['norm_hash'] ?? null),
        ];
    }

    /**
     * The value when it is a non-empty string, else null.
     *
     * @param mixed $value
     * @return string|null
     */
    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Format a Unix time as a database UTC date.
     *
     * @param int $time
     * @return string
     */
    private function date(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }

    /**
     * Unix time of a database UTC date, or null when empty or not valid.
     *
     * @param mixed $value
     * @return int|null
     */
    private function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        $time = strtotime($value . ' UTC');

        return $time === false ? null : $time;
    }

    /**
     * Trim the URL and cut it to the column length.
     *
     * @param string $url
     * @return string
     */
    private function cutUrl(string $url): string
    {
        return mb_substr(trim($url), 0, self::MAX_URL_LENGTH);
    }

    /**
     * Full table name with the prefix.
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Database connection.
     *
     * @return AdapterInterface
     */
    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
