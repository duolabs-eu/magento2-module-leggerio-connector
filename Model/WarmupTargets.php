<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\UrlInterface;
use Magento\Sitemap\Model\ResourceModel\Sitemap\CollectionFactory as SitemapCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds the warmup targets: sitemap URLs per active store view, or the store base URL when a
 * store view has no sitemap.
 */
class WarmupTargets
{
    /**
     * @param StoreManagerInterface $storeManager
     * @param SitemapCollectionFactory $sitemapCollectionFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly SitemapCollectionFactory $sitemapCollectionFactory,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Sitemaps and page URLs of the active store views to warm.
     *
     * @return array{sitemaps: string[], urls: string[]}
     */
    public function collect(): array
    {
        $sitemaps = [];
        $urls = [];

        foreach ($this->storeManager->getStores(false) as $store) {
            if (!$store->isActive()) {
                continue;
            }
            $storeSitemaps = [];
            try {
                $collection = $this->sitemapCollectionFactory->create();
                $collection->addStoreFilter([(int)$store->getId()]);
                foreach ($collection as $sitemap) {
                    $storeSitemaps[] = (string)$sitemap->getSitemapUrl(
                        (string)$sitemap->getSitemapPath(),
                        (string)$sitemap->getSitemapFilename()
                    );
                }
            } catch (\Throwable $e) {
                $this->logger->warning(
                    sprintf(
                        'Leggerio: cannot read sitemaps of store %s: %s',
                        (string)$store->getCode(),
                        $e->getMessage()
                    )
                );
            }

            $storeSitemaps = array_filter($storeSitemaps);
            if ($storeSitemaps === []) {
                $urls[] = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_LINK);
            } else {
                array_push($sitemaps, ...$storeSitemaps);
            }
        }

        return [
            'sitemaps' => array_values(array_unique($sitemaps)),
            'urls' => array_values(array_unique(array_filter($urls))),
        ];
    }
}
