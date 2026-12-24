<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * 0.9.3: "a clean of the full page cache by tags is running" (CacheTypeCleanPlugin). Magento's
 * Magento\PageCache\Model\Cache\Type::clean() dispatches "adminhtml_cache_refresh_type" without a type on every call,
 * also when the built-in page cache cleans only the pages of one saved product (FlushCacheByTags). Without a type
 * that event means "the whole full page cache was cleaned" to MarkAllStaleObserver and FlushAllObserver; inside a
 * clean by tags they leave it alone, and the tags themselves mark their pages stale.
 */
class PageCacheTagClean
{
    /**
     * @var int
     */
    private int $depth = 0;

    /**
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Run $action as a clean by tags.
     *
     * @param callable $action
     * @return mixed what $action returns
     */
    public function run(callable $action): mixed
    {
        $this->depth++;
        try {
            return $action();
        } finally {
            $this->depth--;
        }
    }
}
