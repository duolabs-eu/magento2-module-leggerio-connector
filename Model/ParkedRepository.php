<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Table greenlight_parked (0.9.0): results of the service that arrived after their page was invalidated.
 *
 * A cache clean (an import, "Flush Magento Cache") makes every page stale while their results are on the way; those
 * results were dropped and the copies lost until the page had been warmed and optimized again (site 11, 19.12.2026).
 * Now such a result is kept here with the normalized hash of the HTML it was made from (HtmlNormalizer). When the
 * page is rendered and sent again with the same normalized hash, ResultsPuller stores the parked result as the copy
 * of the new submission (the content is the same, only the form key and random ids differ). A different hash, a
 * newer copy or other delivery settings throw it away; it is never kept longer than ResultsPuller::PARK_TTL.
 */
class ParkedRepository
{
    public const TABLE = 'greenlight_parked';
    private const COMPRESSION_LEVEL = 6;

    /**
     * @param ResourceConnection $resource
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json
    ) {
    }

    /**
     * Keep one result (replaces an earlier one of the page and device).
     *
     * @param string $ref
     * @param string $device
     * @param string $html
     * @param string[] $applied
     * @param string $normHash
     * @param string|null $configFingerprint Delivery settings it was made under
     * @param int $now
     * @param string|null $assetVersion Static content version of the submission it was made from
     * @return void
     */
    public function park(
        string $ref,
        string $device,
        string $html,
        array $applied,
        string $normHash,
        ?string $configFingerprint,
        int $now,
        ?string $assetVersion = null
    ): void {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- compresses the parked copy stored in the database
        $compressed = gzcompress($html, self::COMPRESSION_LEVEL);
        if ($compressed === false) {
            throw new \RuntimeException('Cannot compress the parked copy.');
        }
        $this->connection()->insertOnDuplicate(
            $this->table(),
            [
                'ref' => $ref,
                'device' => $device,
                'html' => $compressed,
                'applied' => $this->json->serialize(array_values($applied)),
                'norm_hash' => $normHash,
                'config_fingerprint' => $configFingerprint,
                'created_at' => CopyRepository::formatDate($now),
                'asset_version' => $assetVersion,
            ],
            ['html', 'applied', 'norm_hash', 'config_fingerprint', 'created_at', 'asset_version']
        );
    }

    /**
     * Parked results whose page has been sent again since (state "submitted"), oldest first, with that page row.
     *
     * @param int $limit
     * @return array<int, array{ref: string, device: string, html: string|null, applied: string[], norm_hash: string,
     *     config_fingerprint: string|null, page_norm_hash: string|null, page_source_hash: string|null,
     *     page_generation: int, page_devices_ready: string[], asset_version: string|null,
     *     page_asset_version: string|null}>
     */
    public function resubmitted(int $limit): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(['k' => $this->table()])
            ->join(
                ['p' => $this->resource->getTableName(PageRepository::TABLE)],
                'p.ref = k.ref',
                [
                    'page_norm_hash' => 'p.norm_hash',
                    'page_source_hash' => 'p.source_hash',
                    'page_generation' => 'p.generation',
                    'page_devices_ready' => 'p.devices_ready',
                    'page_asset_version' => 'p.asset_version',
                ]
            )
            ->where('p.state = ?', PageRepository::STATE_SUBMITTED)
            ->order('k.created_at ASC')
            ->limit(max(1, $limit));
        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            $applied = [];
            try {
                $decoded = $this->json->unserialize((string)($row['applied'] ?? '[]'));
                $applied = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            } catch (\Throwable) {
                $applied = [];
            }
            $devices = trim((string)($row['page_devices_ready'] ?? ''));
            $rows[] = [
                'ref' => (string)$row['ref'],
                'device' => (string)$row['device'],
                'html' => $this->decompress($row['html'] ?? null),
                'applied' => $applied,
                'norm_hash' => (string)$row['norm_hash'],
                'config_fingerprint' => $this->optional($row['config_fingerprint'] ?? null),
                'page_norm_hash' => $this->optional($row['page_norm_hash'] ?? null),
                'page_source_hash' => $this->optional($row['page_source_hash'] ?? null),
                'page_generation' => (int)($row['page_generation'] ?? 0),
                'page_devices_ready' => $devices === '' ? [] : explode(',', $devices),
                'asset_version' => $this->optional($row['asset_version'] ?? null),
                'page_asset_version' => $this->optional($row['page_asset_version'] ?? null),
            ];
        }

        return $rows;
    }

    /**
     * Remove the parked result of one page and device.
     *
     * @param string $ref
     * @param string $device
     * @return void
     */
    public function delete(string $ref, string $device): void
    {
        $this->connection()->delete($this->table(), ['ref = ?' => $ref, 'device = ?' => $device]);
    }

    /**
     * Remove parked results kept since before $cutoff.
     *
     * @param int $cutoff
     * @return int Rows removed
     */
    public function deleteOlderThan(int $cutoff): int
    {
        return $this->connection()->delete($this->table(), ['created_at < ?' => CopyRepository::formatDate($cutoff)]);
    }

    /**
     * The HTML of a stored blob, or null when it cannot be read.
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
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decompresses the parked copy
            $html = @gzuncompress($data);
        } catch (\Throwable) {
            return null;
        }

        return is_string($html) && $html !== '' ? $html : null;
    }

    /**
     * The value when it is a non-empty string, else null.
     *
     * @param mixed $value
     * @return string|null
     */
    private function optional(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Table name.
     *
     * @return string
     */
    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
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
