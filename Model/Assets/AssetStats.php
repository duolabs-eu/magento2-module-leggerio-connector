<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use Magento\Framework\FlagManager;

/**
 * Local asset counters in the flag table ("greenlight_assets"):
 * {"files": N, "bytes": N, "failedLast": N, "cleanedAt": <unix>|null}
 *
 * files / bytes: stored files; grown by every pull that downloads something, recounted exactly by the daily
 * cleanup. failedLast: resources that stayed on the service in the last pull that stored pages.
 */
class AssetStats
{
    public const FLAG_CODE = 'greenlight_assets';

    /**
     * @param FlagManager $flagManager
     */
    public function __construct(private readonly FlagManager $flagManager)
    {
    }

    /**
     * Stored asset statistics: files, bytes, failed downloads and last cleanup time.
     *
     * @return array{files: int, bytes: int, failedLast: int, cleanedAt: int|null}
     */
    public function get(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        $data = is_array($data) ? $data : [];

        return [
            'files' => max(0, (int)($data['files'] ?? 0)),
            'bytes' => max(0, (int)($data['bytes'] ?? 0)),
            'failedLast' => max(0, (int)($data['failedLast'] ?? 0)),
            'cleanedAt' => isset($data['cleanedAt']) ? (int)$data['cleanedAt'] : null,
        ];
    }

    /**
     * Summary for the progress report: {"files": N, "bytes": N, "failedLast": N}.
     *
     * @return array{files: int, bytes: int, failedLast: int}
     */
    public function summary(): array
    {
        $stats = $this->get();

        return ['files' => $stats['files'], 'bytes' => $stats['bytes'], 'failedLast' => $stats['failedLast']];
    }

    /**
     * After a pull that localized pages.
     *
     * @param int $newFiles
     * @param int $newBytes
     * @param int $failed
     * @return void
     */
    public function recordPull(int $newFiles, int $newBytes, int $failed): void
    {
        $stats = $this->get();
        $stats['files'] += max(0, $newFiles);
        $stats['bytes'] += max(0, $newBytes);
        $stats['failedLast'] = max(0, $failed);
        $this->flagManager->saveFlag(self::FLAG_CODE, $stats);
    }

    /**
     * After a cleanup: exact totals of what is left.
     *
     * @param int $files
     * @param int $bytes
     * @param int $cleanedAt
     * @return void
     */
    public function recordClean(int $files, int $bytes, int $cleanedAt): void
    {
        $stats = $this->get();
        $stats['files'] = max(0, $files);
        $stats['bytes'] = max(0, $bytes);
        $stats['cleanedAt'] = $cleanedAt;
        $this->flagManager->saveFlag(self::FLAG_CODE, $stats);
    }
}
