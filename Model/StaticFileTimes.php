<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * When a file below pub/static was last written, as StaticFileHasher and StaticContentMigrator compare it.
 */
interface StaticFileTimes // phpcs:ignore Magento2.NamingConvention.InterfaceName -- public name kept for DI
{
    /**
     * Unix time a file below pub/static was last changed, or null when it does not exist.
     *
     * @param string $file Absolute path
     * @return int|null Unix time; null when it does not exist
     */
    public function changedAt(string $file): ?int;
}
