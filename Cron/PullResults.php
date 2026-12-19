<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\ResultsPuller;

/**
 * greenlight_pull_results, every minute: results, panel commands, ack, progress report.
 */
class PullResults
{
    /**
     * @param Config $config
     * @param ResultsPuller $resultsPuller
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResultsPuller $resultsPuller
    ) {
    }

    /**
     * Pull optimization results from the service when origin delivery is active and configured.
     *
     * @return void
     */
    public function execute(): void
    {
        if ($this->config->isOriginActive() && $this->config->isConfigured()) {
            $this->resultsPuller->pull();
        }
    }
}
