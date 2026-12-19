<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\StaleMarker;
use Magento\Framework\App\Cache\Tag\Resolver;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * clean_cache_by_tags (origin delivery): the same tags Magento cleans from the page cache remove the optimized
 * copies and mark their pages "stale".
 */
class MarkStaleByTagsObserver implements ObserverInterface
{
    /**
     * @param Resolver $tagResolver
     * @param StaleMarker $staleMarker
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Resolver $tagResolver,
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
            $object = $observer->getEvent()->getData('object');
            if (!is_object($object)) {
                return;
            }
            $tags = $this->tagResolver->getTags($object);
            if ($tags) {
                $this->staleMarker->addTags(array_values(array_unique($tags)));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot collect cache tags: ' . $e->getMessage());
        }
    }
}
