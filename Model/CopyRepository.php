<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Durable optimized copies: table greenlight_copy, primary key (ref, device), HTML zlib-compressed.
 *
 * The database is shared by all web nodes and survives cache flushes, deployments and setup:upgrade. A copy belongs
 * to its greenlight_page row (foreign key, cascade) and is found by the page's cache tags through greenlight_page_tag.
 */
class CopyRepository
{
    public const TABLE = 'greenlight_copy';

    /**
     * Layout of a stored copy. Change it only when copies written by an older module version must not be served
     * (they are then deleted on first sight); an ordinary module update keeps it.
     */
    public const COPY_FORMAT = 1;

    private const CHUNK = 500;
    private const COMPRESSION_LEVEL = 6;
    private const JOINED_COLUMNS = [
        'copy_device' => 'c.device',
        'copy_html' => 'c.html',
        'copy_source_hash' => 'c.source_hash',
        'copy_applied' => 'c.applied',
        'copy_asset_version' => 'c.asset_version',
        'copy_format' => 'c.format',
        'copy_created_at' => 'c.created_at',
        'copy_stale_at' => 'c.stale_at',
        'copy_config_fingerprint' => 'c.config_fingerprint',
    ];

    /**
     * @param ResourceConnection $resource
     * @param PageRepository $pageRepository
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly PageRepository $pageRepository,
        private readonly Json $json
    ) {
    }

    /**
     * Insert or replace the copy of (ref, device); a new copy is fresh (stale_at NULL).
     *
     * @param CopyRecord $copy
     * @return void
     */
    public function save(CopyRecord $copy): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- compresses the page copy stored in the database
        $compressed = gzcompress($copy->html, self::COMPRESSION_LEVEL);
        if ($compressed === false) {
            throw new \RuntimeException('Cannot compress the optimized copy.');
        }
        $this->connection()->insertOnDuplicate(
            $this->table(self::TABLE),
            [
                'ref' => $copy->ref,
                'device' => $copy->device,
                'html' => $compressed,
                'source_hash' => $copy->sourceHash,
                'applied' => $this->json->serialize(array_values($copy->applied)),
                'asset_version' => $copy->assetVersion,
                'format' => $copy->format,
                'created_at' => $this->date($copy->createdAt),
                'stale_at' => $copy->staleAt !== null ? $this->date($copy->staleAt) : null,
                'config_fingerprint' => $copy->configFingerprint,
            ],
            [
                'html', 'source_hash', 'applied', 'asset_version', 'format', 'created_at', 'stale_at',
                'config_fingerprint',
            ]
        );
    }

    /**
     * Read the page row and the device's copy with one primary-key query.
     *
     * Request path, fast layer missed: ONE primary-key query returns both the page row (for the submission
     * decision) and the copy of the device.
     *
     * @param string $ref
     * @param string $device
     * @return array{page: array<string, mixed>|null, copy: CopyRecord|null}
     */
    public function findForRequest(string $ref, string $device): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['p' => $this->table(PageRepository::TABLE)])
            ->joinLeft(
                ['c' => $this->table(self::TABLE)],
                $connection->quoteInto('c.ref = p.ref AND c.device = ?', $device),
                self::JOINED_COLUMNS
            )
            ->where('p.ref = ?', $ref)
            ->limit(1);
        $row = $connection->fetchRow($select);
        if (!is_array($row) || $row === []) {
            return ['page' => null, 'copy' => null];
        }
        $copy = null;
        if (isset($row['copy_device']) && $row['copy_device'] !== '') {
            $copy = $this->toRecord($ref, (string)$row['copy_device'], [
                'html' => $row['copy_html'] ?? null,
                'source_hash' => $row['copy_source_hash'] ?? null,
                'applied' => $row['copy_applied'] ?? null,
                'asset_version' => $row['copy_asset_version'] ?? null,
                'format' => $row['copy_format'] ?? null,
                'created_at' => $row['copy_created_at'] ?? null,
                'stale_at' => $row['copy_stale_at'] ?? null,
                'config_fingerprint' => $row['copy_config_fingerprint'] ?? null,
            ]);
        }
        $page = array_diff_key($row, self::JOINED_COLUMNS);

        return ['page' => $this->pageRepository->normalizeRow($page), 'copy' => $copy];
    }

    /**
     * Request path, after a copy read from the table was written to the fast layer: ONE primary-key query that
     * returns what identifies the stored version now, without the HTML:
     * SELECT p.generation, c.source_hash, c.created_at, c.stale_at FROM greenlight_page p
     * LEFT JOIN greenlight_copy c ON c.ref = p.ref AND c.device = ? WHERE p.ref = ? LIMIT 1.
     *
     * @param string $ref
     * @param string $device
     * @return array<string, mixed>|null ['generation' => int, 'copy' => null | ['source_hash' => string,
     *     'created_at' => int|null, 'stale_at' => int|null]]; null when the page row does not exist, copy null when
     *     the page has no copy of the device
     */
    public function currentVersion(string $ref, string $device): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['p' => $this->table(PageRepository::TABLE)], ['generation'])
            ->joinLeft(
                ['c' => $this->table(self::TABLE)],
                $connection->quoteInto('c.ref = p.ref AND c.device = ?', $device),
                [
                    'copy_device' => 'c.device',
                    'copy_source_hash' => 'c.source_hash',
                    'copy_created_at' => 'c.created_at',
                    'copy_stale_at' => 'c.stale_at',
                ]
            )
            ->where('p.ref = ?', $ref)
            ->limit(1);
        $row = $connection->fetchRow($select);
        if (!is_array($row) || $row === []) {
            return null;
        }
        $copy = null;
        if (isset($row['copy_device']) && $row['copy_device'] !== '') {
            $copy = [
                'source_hash' => (string)($row['copy_source_hash'] ?? ''),
                'created_at' => $this->timestamp($row['copy_created_at'] ?? null),
                'stale_at' => $this->timestamp($row['copy_stale_at'] ?? null),
            ];
        }

        return ['generation' => (int)($row['generation'] ?? 0), 'copy' => $copy];
    }

    /**
     * Copy of a page for a device, or null.
     *
     * @param string $ref
     * @param string $device
     * @return CopyRecord|null
     */
    public function find(string $ref, string $device): ?CopyRecord
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('ref = ?', $ref)
            ->where('device = ?', $device)
            ->limit(1);
        $row = $connection->fetchRow($select);

        return is_array($row) && $row !== [] ? $this->toRecord($ref, $device, $row) : null;
    }

    /**
     * Delete the copy row of the device only while it is still this exact version (source hash and creation time),
     * so a newer copy committed after the caller read the row is kept:
     * DELETE FROM greenlight_copy WHERE ref = ? AND device = ? AND source_hash = ? AND created_at = ?
     *
     * @param string $ref
     * @param string $device
     * @param string $sourceHash
     * @param int $createdAt Unix time, as CopyRecord::$createdAt
     * @return int Deleted rows (0 when the row was replaced or is gone)
     */
    public function deleteIfVersion(string $ref, string $device, string $sourceHash, int $createdAt): int
    {
        return $this->connection()->delete(
            $this->table(self::TABLE),
            [
                'ref = ?' => $ref,
                'device = ?' => $device,
                'source_hash = ?' => $sourceHash,
                'created_at = ?' => $this->date($createdAt),
            ]
        );
    }

    /**
     * Delete the copies of the pages carrying any of the tags.
     *
     * Called by StaleMarker after the entity commit (post-commit callback, at transaction level 0), so each statement
     * runs in autocommit: its locks are released at once, the entity transaction never holds them. Both statements
     * are still current (locking) reads, never a snapshot, so that a caller inside a transaction (a purge, a test)
     * gets the same result: under REPEATABLE READ a plain SELECT would read the snapshot taken at the transaction's
     * first read and miss a copy committed after it. SELECT ... FOR UPDATE reads the latest committed copies, which
     * are the refs returned for the fast layer; the DELETE joined to the tags is itself a current read and removes
     * every copy of the tags committed until then. A lock conflict (deadlock / lock wait timeout) is thrown to the
     * caller, which retries (StaleMarker).
     *
     * @param string[] $tags
     * @return string[] Refs whose copies were deleted
     */
    public function deleteByTags(array $tags): array
    {
        $tags = array_values(array_unique(array_filter($tags, static fn ($t) => is_string($t) && $t !== '')));
        if ($tags === []) {
            return [];
        }
        $connection = $this->connection();
        $refs = [];
        foreach (array_chunk($tags, self::CHUNK) as $chunk) {
            $locking = $this->copiesOfTags($connection, $chunk)->distinct()->forUpdate(true);
            foreach ($connection->fetchCol($locking) as $ref) {
                $refs[(string)$ref] = true;
            }
            // DELETE `c` FROM greenlight_copy AS c INNER JOIN greenlight_page_tag AS t ON t.ref = c.ref WHERE ...
            $connection->query($connection->deleteFromSelect($this->copiesOfTags($connection, $chunk), 'c'));
        }

        return array_map('strval', array_keys($refs));
    }

    /**
     * Select the refs of the copies whose pages have one of the tags.
     *
     * @param AdapterInterface $connection
     * @param string[] $tags
     * @return Select Copies (alias c) of the pages carrying any of the tags (alias t)
     */
    private function copiesOfTags(AdapterInterface $connection, array $tags): Select
    {
        return $connection->select()
            ->from(['c' => $this->table(self::TABLE)], ['ref'])
            ->join(['t' => $this->table(PageRepository::TAG_TABLE)], 't.ref = c.ref', [])
            ->where('t.tag IN (?)', $tags);
    }

    /**
     * Delete the copies of these pages (all devices).
     *
     * @param string[] $refs
     * @return int Rows deleted
     */
    public function deleteByRefs(array $refs): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($refs)), self::CHUNK) as $chunk) {
            $deleted += $this->connection()->delete($this->table(self::TABLE), ['ref IN (?)' => $chunk]);
        }

        return $deleted;
    }

    /**
     * Delete all copies.
     *
     * @return int Rows deleted
     */
    public function deleteAll(): int
    {
        return $this->connection()->delete($this->table(self::TABLE));
    }

    /**
     * Full cache flush: every fresh copy becomes stale now (already stale copies keep their time).
     *
     * @param int $now
     * @return int Rows changed
     */
    public function markAllStale(int $now): int
    {
        return $this->connection()->update(
            $this->table(self::TABLE),
            ['stale_at' => $this->date($now)],
            ['stale_at IS NULL']
        );
    }

    /**
     * Copies of the current format made for another static content version (StaticContentMigrator), one batch:
     * SELECT * FROM greenlight_copy WHERE format = ? AND (asset_version < ? OR asset_version > ?) LIMIT ?
     * Written as two ranges of the index GREENLIGHT_COPY_ASSET_VERSION (NULL matches neither), so the rows of the
     * current version, usually nearly all, are skipped by the index instead of read and filtered. Every row returned
     * is rewritten to the current version or deleted by the caller, or (files still being written) left for the next
     * pull, so the next batch needs no offset.
     * With $fingerprint, only copies stored under it or without one (older module version, left to the baseline)
     * are returned: a copy of other delivery settings can never be served, migrating it would only count it as kept;
     * the delivery settings check (DeliveryConfigWatcher, CopyStore) deletes it.
     *
     * @param string $current
     * @param int $limit
     * @param string|null $fingerprint Current Config::getDeliveryFingerprint(); null or '' = not checked
     * @return array<int, array{ref: string, device: string, version: string, copy: CopyRecord|null}> copy null:
     *     the row cannot be read (corrupt)
     */
    public function findOtherVersion(string $current, int $limit, ?string $fingerprint = null): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE))
            ->where('format = ?', self::COPY_FORMAT)
            ->where(
                $connection->quoteInto('asset_version < ?', $current)
                . ' OR ' . $connection->quoteInto('asset_version > ?', $current)
            )
            ->limit($limit);
        if ($fingerprint !== null && $fingerprint !== '') {
            $select->where(
                'config_fingerprint IS NULL OR ' . $connection->quoteInto('config_fingerprint = ?', $fingerprint)
            );
        }
        $found = [];
        foreach ($connection->fetchAll($select) as $row) {
            $ref = (string)$row['ref'];
            $device = (string)$row['device'];
            $found[] = [
                'ref' => $ref,
                'device' => $device,
                'version' => (string)$row['asset_version'],
                'copy' => $this->toRecord($ref, $device, $row),
            ];
        }

        return $found;
    }

    /**
     * Point a copy at another static content version: new HTML and asset_version, only while the row is still the
     * version that was read (source hash, creation time, old asset_version), so a newer copy is never overwritten.
     * Creation and stale times are kept.
     *
     * @param CopyRecord $copy The row as read (assetVersion = the old version)
     * @param string $html Rewritten HTML
     * @param string $version New static version
     * @return int Rows changed (0: the row was replaced, deleted or already rewritten)
     */
    public function rewriteIfVersion(CopyRecord $copy, string $html, string $version): int
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- compresses the page copy stored in the database
        $compressed = gzcompress($html, self::COMPRESSION_LEVEL);
        if ($compressed === false || $copy->assetVersion === null) {
            return 0;
        }

        return $this->connection()->update(
            $this->table(self::TABLE),
            ['html' => $compressed, 'asset_version' => $version],
            [
                'ref = ?' => $copy->ref,
                'device = ?' => $copy->device,
                'source_hash = ?' => $copy->sourceHash,
                'created_at = ?' => $this->date($copy->createdAt),
                'asset_version = ?' => $copy->assetVersion,
            ]
        );
    }

    /**
     * Delete a copy of another static version, only while the row is still the one that was read.
     *
     * @param string $ref
     * @param string $device
     * @param string $version The row's asset_version as read
     * @param CopyRecord|null $copy The row as read; null = unreadable row (only ref, device and version are checked)
     * @return int Rows deleted
     */
    public function deleteIfAssetVersion(string $ref, string $device, string $version, ?CopyRecord $copy): int
    {
        $where = ['ref = ?' => $ref, 'device = ?' => $device, 'asset_version = ?' => $version];
        if ($copy !== null) {
            $where['source_hash = ?'] = $copy->sourceHash;
            $where['created_at = ?'] = $this->date($copy->createdAt);
        }

        return $this->connection()->delete($this->table(self::TABLE), $where);
    }

    /**
     * Whether any copy was stored for this static content version.
     *
     * @param string $version
     * @return bool A copy of this static version exists
     */
    public function hasVersion(string $version): bool
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['ref'])
            ->where('asset_version = ?', $version)
            ->limit(1);

        return $connection->fetchOne($select) !== false;
    }

    /**
     * Copies of another copy format, made for another static content version or under other delivery settings
     * (configuration fingerprint) can never be served again.
     * CopyStore passes no version: copies of another static version are StaticContentMigrator's; a version is passed
     * only when the static files cannot be compared (then every copy of another version is deleted at once).
     *
     * @param string|null $assetVersion Current static version; null = unknown (not checked)
     * @param string|null $fingerprint Current Config::getDeliveryFingerprint(); null = not checked. Copies without
     *                                 a fingerprint (older module version) are kept here, see deleteOtherFingerprints()
     * @return int Rows deleted
     */
    public function deleteMismatched(?string $assetVersion, ?string $fingerprint = null): int
    {
        $connection = $this->connection();
        $condition = $connection->quoteInto('format <> ?', self::COPY_FORMAT);
        if ($assetVersion !== null) {
            $condition .= ' OR ' . $connection->quoteInto(
                '(asset_version IS NOT NULL AND asset_version <> ?)',
                $assetVersion
            );
        }
        if ($fingerprint !== null) {
            $condition .= ' OR ' . $connection->quoteInto(
                '(config_fingerprint IS NOT NULL AND config_fingerprint <> ?)',
                $fingerprint
            );
        }

        return $connection->delete($this->table(self::TABLE), [$condition]);
    }

    /**
     * Delete every copy not stored under the current delivery settings fingerprint.
     *
     * Delivery settings changed (DeliveryConfigWatcher): every copy not stored under the current fingerprint is
     * deleted, copies without one (older module version) included.
     *
     * @param string $fingerprint
     * @return int Rows deleted
     */
    public function deleteOtherFingerprints(string $fingerprint): int
    {
        $connection = $this->connection();

        return $connection->delete(
            $this->table(self::TABLE),
            [$connection->quoteInto('config_fingerprint IS NULL OR config_fingerprint <> ?', $fingerprint)]
        );
    }

    /**
     * Next copies stored without a fingerprint (older module version), HTML decompressed.
     *
     * First pull after the module update that added the fingerprint (DeliveryConfigWatcher baseline): the next
     * copies stored without one (older module version), HTML decompressed (null when it cannot be read).
     *
     * @param int $limit
     * @return array<int, array{ref: string, device: string, html: string|null}>
     */
    public function findUnstamped(int $limit): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['ref', 'device', 'html'])
            ->where('config_fingerprint IS NULL')
            ->limit(max(1, $limit));
        $copies = [];
        foreach ($connection->fetchAll($select) as $row) {
            $copies[] = [
                'ref' => (string)$row['ref'],
                'device' => (string)$row['device'],
                'html' => $this->decompress($row['html'] ?? null),
            ];
        }

        return $copies;
    }

    /**
     * Copies stored without a fingerprint (older module version) that the baseline has not checked yet.
     *
     * @return int
     */
    public function countUnstamped(): int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(self::TABLE), ['n' => new \Zend_Db_Expr('COUNT(*)')])
            ->where('config_fingerprint IS NULL');

        return (int)$connection->fetchOne($select);
    }

    /**
     * Give the listed copies without a fingerprint the current one (a copy replaced meanwhile keeps its own).
     *
     * @param string $fingerprint
     * @param array[] $keys [ref, device] pairs
     * @return int Rows changed
     */
    public function stampFingerprint(string $fingerprint, array $keys): int
    {
        $condition = $this->unstampedKeysCondition($keys);
        if ($condition === null) {
            return 0;
        }

        return $this->connection()->update(
            $this->table(self::TABLE),
            ['config_fingerprint' => $fingerprint],
            [$condition]
        );
    }

    /**
     * Delete the listed copies while they still have no fingerprint (a copy replaced meanwhile is kept).
     *
     * @param array[] $keys [ref, device] pairs
     * @return int Rows deleted
     */
    public function deleteUnstamped(array $keys): int
    {
        $condition = $this->unstampedKeysCondition($keys);
        if ($condition === null) {
            return 0;
        }

        return $this->connection()->delete($this->table(self::TABLE), [$condition]);
    }

    /**
     * Condition for the listed copies that still have no fingerprint; null for an empty list.
     *
     * @param array[] $keys [ref, device] pairs
     * @return string|null
     */
    private function unstampedKeysCondition(array $keys): ?string
    {
        $connection = $this->connection();
        $byDevice = [];
        foreach ($keys as [$ref, $device]) {
            $byDevice[(string)$device][(string)$ref] = true;
        }
        $parts = [];
        foreach ($byDevice as $device => $refs) {
            $parts[] = '(' . $connection->quoteInto('device = ?', (string)$device)
                . ' AND ' . $connection->quoteInto('ref IN (?)', array_map('strval', array_keys($refs))) . ')';
        }

        return $parts === [] ? null : 'config_fingerprint IS NULL AND (' . implode(' OR ', $parts) . ')';
    }

    /**
     * Counts for greenlight:status, the admin and the progress report. A copy is fresh until it is marked stale or
     * older than $lifetime (+ the per-page share of CopyStore::ageLimit(); 0 = no age limit); stale for $staleMax
     * seconds after that; expired (kept, not served) afterwards.
     *
     * @param int $now
     * @param int $lifetime
     * @param int $staleMax
     * @return array{total: int, fresh: int, stale: int, expired: int, bytes: int}
     */
    public function stats(int $now, int $lifetime, int $staleMax): array
    {
        $connection = $this->connection();
        $lifetime = max(0, $lifetime);
        if ($lifetime > 0) {
            $edge = sprintf(
                "DATE_ADD(created_at, INTERVAL (%d + CRC32(CONCAT(ref, '|', device)) %% %d) SECOND)",
                $lifetime,
                intdiv($lifetime, 10) + 1
            );
            $staleFrom = sprintf('LEAST(COALESCE(stale_at, %1$s), %1$s)', $edge);
        } else {
            $staleFrom = "COALESCE(stale_at, '9999-12-31 00:00:00')";
        }
        $nowSql = $connection->quote($this->date($now));
        $limitSql = $connection->quote($this->date($now - max(0, $staleMax)));
        $select = $connection->select()->from($this->table(self::TABLE), [
            'total' => new \Zend_Db_Expr('COUNT(*)'),
            'fresh' => new \Zend_Db_Expr(sprintf('COALESCE(SUM(%s > %s), 0)', $staleFrom, $nowSql)),
            'stale' => new \Zend_Db_Expr(sprintf(
                'COALESCE(SUM(%1$s <= %2$s AND %1$s > %3$s), 0)',
                $staleFrom,
                $nowSql,
                $limitSql
            )),
            'bytes' => new \Zend_Db_Expr('COALESCE(SUM(LENGTH(html)), 0)'),
        ]);
        $row = $connection->fetchRow($select);
        $row = is_array($row) ? $row : [];
        $total = (int)($row['total'] ?? 0);
        $fresh = (int)($row['fresh'] ?? 0);
        $stale = (int)($row['stale'] ?? 0);

        return [
            'total' => $total,
            'fresh' => $fresh,
            'stale' => $stale,
            'expired' => max(0, $total - $fresh - $stale),
            'bytes' => (int)($row['bytes'] ?? 0),
        ];
    }

    /**
     * Build a copy record from a table row; null when the HTML or creation time cannot be read.
     *
     * @param string $ref
     * @param string $device
     * @param array<string,mixed> $row html, source_hash, applied, asset_version, format, created_at, stale_at,
     *                                  config_fingerprint
     * @return CopyRecord|null Null when the row cannot be read (corrupt data)
     */
    private function toRecord(string $ref, string $device, array $row): ?CopyRecord
    {
        $html = $this->decompress($row['html'] ?? null);
        $createdAt = $this->timestamp($row['created_at'] ?? null);
        if ($html === null || $html === '' || $createdAt === null) {
            return null;
        }
        $applied = [];
        if (is_string($row['applied'] ?? null) && $row['applied'] !== '') {
            try {
                $decoded = $this->json->unserialize($row['applied']);
                $applied = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            } catch (\InvalidArgumentException) {
                $applied = [];
            }
        }
        $version = $row['asset_version'] ?? null;
        $fingerprint = $row['config_fingerprint'] ?? null;

        return new CopyRecord(
            $ref,
            $device,
            $html,
            (string)($row['source_hash'] ?? ''),
            $applied,
            is_string($version) && $version !== '' ? $version : null,
            (int)($row['format'] ?? 0),
            $createdAt,
            $this->timestamp($row['stale_at'] ?? null),
            is_string($fingerprint) && $fingerprint !== '' ? $fingerprint : null
        );
    }

    /**
     * Decompress stored HTML; null when it cannot be read.
     *
     * @param mixed $data
     * @return string|null
     */
    private function decompress(mixed $data): ?string
    {
        if (!is_string($data) || $data === '') {
            return null;
        }
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decompresses the page copy stored in the database
            $html = gzuncompress($data);
        } catch (\Throwable) {
            return null;
        }

        return is_string($html) ? $html : null;
    }

    /**
     * Column value of created_at / stale_at (UTC datetime); also used by data patches that mark copies stale.
     *
     * @param int $time
     * @return string
     */
    public static function formatDate( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        int $time
    ): string {
        return gmdate('Y-m-d H:i:s', $time);
    }

    /**
     * Format a Unix time as a database date.
     *
     * @param int $time
     * @return string
     */
    private function date(int $time): string
    {
        return self::formatDate($time);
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
