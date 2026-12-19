<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\Assets\AssetCleaner;

/**
 * greenlight_assets_clean, daily: deletes local images and fonts not used for greenlight/assets/retention_days.
 */
class CleanAssets
{
    /**
     * @param AssetCleaner $assetCleaner
     */
    public function __construct(private readonly AssetCleaner $assetCleaner)
    {
    }

    /**
     * Delete local asset files older than the retention period.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->assetCleaner->clean();
    }
}
