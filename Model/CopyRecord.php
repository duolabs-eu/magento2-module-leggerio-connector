<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * One stored optimized copy (a row of greenlight_copy, or the same data from the fast cache layer).
 */
class CopyRecord
{
    /**
     * @param string $ref Page cache identifier
     * @param string $device mobile|desktop
     * @param string $html Optimized HTML (uncompressed)
     * @param string $sourceHash SHA-256 of the submitted HTML
     * @param string[] $applied Optimizations reported by the service
     * @param string|null $assetVersion Static content version the copy refers to; null = unknown
     * @param int $format CopyRepository::COPY_FORMAT at the time the copy was stored
     * @param int $createdAt Unix time the copy was stored
     * @param int|null $staleAt Unix time the copy was marked stale (full cache flush); null = not marked
     * @param string|null $configFingerprint Config::getDeliveryFingerprint() when the copy was stored; null = unknown
     *                                       (older module version; stamped by the first pull, see
     *                                       DeliveryConfigWatcher)
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $device,
        public readonly string $html,
        public readonly string $sourceHash,
        public readonly array $applied,
        public readonly ?string $assetVersion,
        public readonly int $format,
        public readonly int $createdAt,
        public readonly ?int $staleAt = null,
        public readonly ?string $configFingerprint = null
    ) {
    }
}
