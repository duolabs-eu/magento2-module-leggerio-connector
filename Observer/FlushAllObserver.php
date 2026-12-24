<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\PageCacheTagClean;
use DuoLabs\LeggerioConnector\Model\TagBuffer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Events that mean "everything changed": request a full purge. 0.9.3: not "adminhtml_cache_refresh_type" without a
 * type inside a clean by tags (PageCacheTagClean): its tags are purged by CacheTypeCleanPlugin.
 */
class FlushAllObserver implements ObserverInterface
{
    /**
     * @param TagBuffer $tagBuffer
     * @param LoggerInterface $logger
     * @param PageCacheTagClean $tagClean
     */
    public function __construct(
        private readonly TagBuffer $tagBuffer,
        private readonly LoggerInterface $logger,
        private readonly PageCacheTagClean $tagClean
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            if ($event->getName() === 'adminhtml_cache_refresh_type' && $this->tagClean->isActive()) {
                $type = $event->getData('type');
                if ($type === null || $type === '') {
                    return;
                }
            }
            $this->tagBuffer->addAll();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot schedule full purge: ' . $e->getMessage());
        }
    }
}
