<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\Config;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Deletes local asset files by age: files not written or reused (touched when a page using
 * them is stored) for greenlight/assets/retention_days days. Runs from the daily cron job greenlight_assets_clean,
 * once a day from greenlight:run (shops without Magento cron) and from greenlight:assets:clean.
 *
 * Runs regardless of the licence and of the "local assets" setting: files expire by age in every case.
 */
class AssetCleaner
{
    public const LOCK_NAME = 'greenlight_assets_clean';
    public const INTERVAL = 86400;

    /**
     * @param AssetStorage $storage
     * @param AssetStats $stats
     * @param Config $config
     * @param LockManagerInterface $lockManager
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AssetStorage $storage,
        private readonly AssetStats $stats,
        private readonly Config $config,
        private readonly LockManagerInterface $lockManager,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Delete local asset files older than the retention period (all with $all) and record the stats.
     *
     * @param bool $all Delete every file, whatever its age
     * @return array{deleted: int, deletedBytes: int, files: int, bytes: int, skipped: string|null}
     */
    public function clean(bool $all = false): array
    {
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return ['deleted' => 0, 'deletedBytes' => 0, 'files' => 0, 'bytes' => 0,
                'skipped' => 'another cleanup is running'];
        }
        try {
            $now = $this->clock->now();
            $olderThan = $all ? null : $now - $this->config->getAssetsRetentionDays() * 86400;
            $report = $this->storage->clean($olderThan, $now);
            $this->stats->recordClean($report['files'], $report['bytes'], $now);
            if ($report['deleted'] > 0) {
                $this->logger->info(sprintf(
                    'Leggerio: deleted %d local asset file(s), %d bytes; %d file(s) kept.',
                    $report['deleted'],
                    $report['deletedBytes'],
                    $report['files']
                ));
            }

            return $report + ['skipped' => null];
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * The daily cleanup, if the last one is a day old or never ran (greenlight:run).
     *
     * @return array{deleted: int, deletedBytes: int, files: int, bytes: int, skipped: string|null}|null
     *     Null when it was not due
     */
    public function cleanIfDue(): ?array
    {
        $cleanedAt = $this->stats->get()['cleanedAt'];
        if ($cleanedAt !== null && $this->clock->now() - $cleanedAt < self::INTERVAL) {
            return null;
        }

        return $this->clean();
    }
}
