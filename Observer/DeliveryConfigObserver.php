<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\DeliveryConfigWatcher;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * The module's configuration section was saved in the admin (admin_system_config_changed_section_greenlight, after
 * the configuration was reloaded): changed delivery settings (service URL, field data script, local assets) are
 * applied at once instead of with the next pull, see DeliveryConfigWatcher. Never fails the save; a failure is
 * retried by the next pull.
 */
class DeliveryConfigObserver implements ObserverInterface
{
    /**
     * @param DeliveryConfigWatcher $watcher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly DeliveryConfigWatcher $watcher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $this->watcher->check();
        } catch (\Throwable $e) {
            $this->logger->error(
                'Leggerio: changed delivery settings not applied yet, retried by the next pull: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
