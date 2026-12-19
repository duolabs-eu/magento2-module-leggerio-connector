<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\CacheInvalidate\Model\PurgeCache;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Psr\Log\LoggerInterface;

/**
 * Purges single pages from Varnish by their own tag gl_<12 hex of sha1(ref)>, with Magento's PURGE mechanism and
 * the same tag pattern Magento_CacheInvalidate uses.
 */
class VarnishPurger
{
    public const TAG_PATTERN = '((^|,)%s(,|$))';

    /**
     * @param PageCacheConfig $pageCacheConfig
     * @param PurgeCache $purgeCache
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageCacheConfig $pageCacheConfig,
        private readonly PurgeCache $purgeCache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Whether the full page cache is enabled and uses Varnish.
     *
     * @return bool
     */
    public function isVarnish(): bool
    {
        return (int)$this->pageCacheConfig->getType() === PageCacheConfig::VARNISH
            && $this->pageCacheConfig->isEnabled();
    }

    /**
     * Purge the pages from Varnish by their page tags; returns the tag patterns sent.
     *
     * @param string[] $refs
     * @return string[] Tag patterns sent
     */
    public function purgePages(array $refs): array
    {
        if ($refs === [] || !$this->isVarnish()) {
            return [];
        }
        $patterns = [];
        foreach (array_unique($refs) as $ref) {
            $patterns[] = sprintf(self::TAG_PATTERN, OriginDelivery::pageTag((string)$ref));
        }
        try {
            if (!$this->purgeCache->sendPurgeRequest($patterns)) {
                $this->logger->warning('Leggerio: Varnish purge of optimized pages was not accepted by all servers.');
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: Varnish purge failed: ' . $e->getMessage());
        }

        return $patterns;
    }
}
