<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\Warmer;

/**
 * greenlight_warm, every minute: requests pending / stale pages of the own shop.
 */
class WarmPages
{
    /**
     * @param Warmer $warmer
     */
    public function __construct(private readonly Warmer $warmer)
    {
    }

    /**
     * Run one warm-up batch.
     *
     * @return void
     */
    public function execute(): void
    {
        $this->warmer->run();
    }
}
