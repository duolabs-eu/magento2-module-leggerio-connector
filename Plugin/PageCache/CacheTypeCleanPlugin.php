<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\PageCache;

use DuoLabs\LeggerioConnector\Model\PageCacheTagClean;
use DuoLabs\LeggerioConnector\Model\PriceReindexScope;
use DuoLabs\LeggerioConnector\Model\StaleMarker;
use DuoLabs\LeggerioConnector\Model\TagBuffer;
use Magento\PageCache\Model\Cache\Type;
use Psr\Log\LoggerInterface;

/**
 * 0.9.3: a clean of the built-in full page cache by tags is not a full flush.
 *
 * Type::clean() dispatches "adminhtml_cache_refresh_type" without a type whatever it cleans. With the built-in page
 * cache, saving one product (FlushCacheByTags: clean MATCHING_ANY_TAG ["cat_p_6", ...]) therefore made every page
 * stale and started a full warm-up (stand 2.4.9-cf, 24.12.2026). Now a clean by tags runs inside PageCacheTagClean,
 * the observers of that event skip it, and its tags mark only their own pages stale (origin delivery) or are
 * purged by tag (proxy delivery), as with Varnish. A clean of everything (no mode or CLEANING_MODE_ALL:
 * cache:clean full_page, Flush Magento Cache; a tag list that is empty or holds the type's own tag "FPC"; any other
 * mode) is a full flush, as before.
 */
class CacheTypeCleanPlugin
{
    private const TAG_MODES = [\Zend_Cache::CLEANING_MODE_MATCHING_TAG, \Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG];

    /**
     * @param PageCacheTagClean $tagClean
     * @param StaleMarker $staleMarker
     * @param TagBuffer $tagBuffer
     * @param LoggerInterface $logger
     * @param PriceReindexScope $priceReindex
     */
    public function __construct(
        private readonly PageCacheTagClean $tagClean,
        private readonly StaleMarker $staleMarker,
        private readonly TagBuffer $tagBuffer,
        private readonly LoggerInterface $logger,
        private readonly PriceReindexScope $priceReindex
    ) {
    }

    /**
     * @param Type $subject
     * @param callable $proceed
     * @param string $mode
     * @param array<int|string,mixed> $tags
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundClean(
        Type $subject,
        callable $proceed,
        $mode = \Zend_Cache::CLEANING_MODE_ALL,
        array $tags = []
    ) {
        $byTags = $this->tagsOf($mode, $tags);
        if ($byTags === []) {
            return $proceed($mode, $tags);
        }
        try {
            // 0.9.4: during a full price reindex its generic tags are held back (PriceReindexScope); still a clean by tags.
            $act = $this->priceReindex->filter($byTags);
            if ($act !== []) {
                $this->staleMarker->addTags($act);
                $this->tagBuffer->addTags($act);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot collect cleaned page cache tags: ' . $e->getMessage());
        }
        return $this->tagClean->run(static fn () => $proceed($mode, $tags));
    }

    /**
     * The tags of a clean that removes only the pages carrying them; [] for a clean of everything.
     *
     * @param mixed $mode
     * @param array<int|string,mixed> $tags
     * @return list<string>
     */
    private function tagsOf(mixed $mode, array $tags): array
    {
        if (!in_array($mode, self::TAG_MODES, true)) {
            return [];
        }
        $found = [];
        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                continue;
            }
            if ($tag === Type::CACHE_TAG) {
                return []; // every page of the type carries it
            }
            $found[$tag] = true;
        }
        return array_keys($found);
    }
}
