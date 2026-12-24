<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\TagBuffer;
use DuoLabs\LeggerioConnector\Model\PriceReindexScope;
use Magento\Framework\App\Cache\Tag\Resolver;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * clean_cache_by_tags: resolves invalidation tags of the object exactly like Magento_CacheInvalidate does
 * and puts them into the request buffer.
 */
class CleanCacheByTagsObserver implements ObserverInterface
{
    /**
     * @param Resolver $tagResolver
     * @param TagBuffer $tagBuffer
     * @param LoggerInterface $logger
     * @param PriceReindexScope $priceReindex
     */
    public function __construct(
        private readonly Resolver $tagResolver,
        private readonly TagBuffer $tagBuffer,
        private readonly LoggerInterface $logger,
        private readonly PriceReindexScope $priceReindex
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $object = $observer->getEvent()->getData('object');
            if (!is_object($object)) {
                return;
            }
            // 0.9.4: generic tags of a full price reindex are held back (PriceReindexScope).
            $tags = $this->priceReindex->filter($this->tagResolver->getTags($object));
            if ($tags) {
                $this->tagBuffer->addTags($tags);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot collect cache tags: ' . $e->getMessage());
        }
    }
}
