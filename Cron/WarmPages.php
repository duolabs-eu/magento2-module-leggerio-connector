<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\FirstWarmup;
use DuoLabs\LeggerioConnector\Model\Warmer;

/**
 * greenlight_warm, every minute: requests pending / stale pages of the own shop. Since 0.9.1 it first starts the shop's
 * first warm-up by itself when it is due (FirstWarmup).
 */
class WarmPages
{
    /**
     * @param Warmer $warmer
     * @param FirstWarmup $firstWarmup
     */
    public function __construct(
        private readonly Warmer $warmer,
        private readonly FirstWarmup $firstWarmup
    ) {
    }

    /**
     * Run one warm-up batch.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->firstWarmup->startIfDue();
        $this->warmer->run();
    }
}
