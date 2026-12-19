<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\StaleMarker;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Psr\Log\LoggerInterface;

/**
 * Full cache flush (origin delivery): copies are kept and served as stale (or deleted, "keep_on_flush" off), every
 * known page becomes "stale", see StaleMarker. "adminhtml_cache_refresh_type" counts only for the full page cache
 * (it is also dispatched when the full page cache is cleaned, without a type). Refreshing only "greenlight_pages"
 * drops the fast copy layer, which Magento does itself; the copies in the table stay as they are.
 */
class MarkAllStaleObserver implements ObserverInterface
{
    private const PAGE_TYPES = [FullPageCache::TYPE_IDENTIFIER];

    /**
     * @param StaleMarker $staleMarker
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StaleMarker $staleMarker,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event->getName() === 'adminhtml_cache_refresh_type') {
                $type = $event->getData('type');
                if (is_string($type) && $type !== '' && !in_array($type, self::PAGE_TYPES, true)) {
                    return;
                }
            }
            $this->staleMarker->addAll();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot mark pages stale: ' . $e->getMessage());
        }
    }
}
