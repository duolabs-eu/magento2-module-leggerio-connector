<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\ConsentSync;
use Psr\Log\LoggerInterface;

/**
 * greenlight_consent_sync, every 5 minutes: the client's consent in effect on the service (also when changed in the
 * Leggerio dashboard) is taken over, a local change the service does not have yet is sent again (ConsentSync).
 */
class SyncConsent
{
    /**
     * @param ConsentSync $consentSync
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ConsentSync $consentSync,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Sync the consent settings with the Leggerio service.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->consentSync->sync();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: consent not synced: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
