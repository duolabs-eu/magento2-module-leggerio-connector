<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\TagBuffer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Events that mean "everything changed": request a full purge.
 */
class FlushAllObserver implements ObserverInterface
{
    /**
     * @param TagBuffer $tagBuffer
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly TagBuffer $tagBuffer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $this->tagBuffer->addAll();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot schedule full purge: ' . $e->getMessage());
        }
    }
}
