<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\PageCache\Model\Cache\Type as FullPageCache;

/**
 * Notices page cache flushes that dispatch no event (setup:upgrade, cache:clean by other tools) and static content
 * version changes, for the pull cron.
 *
 * A sentinel entry in the full_page cache type holds the static version seen last. Missing → the page cache was flushed
 * since the last check (handled like a full flush); other value → the static version changed (reported;
 * StaticContentMigrator keeps or deletes the copies of the old version by content). The flush observers write it again
 * after they handled a flush, so a flush is not handled twice. Cleaning only greenlight_pages never touches it.
 */
class FlushDetector
{
    public const RESULT_FLUSH = 'flush';
    public const RESULT_VERSION = 'version';
    public const KEY = 'greenlight_flush_sentinel';
    private const LIFETIME = 604800;
    private const NO_VERSION = '-';

    /**
     * @param FullPageCache $pageCache
     * @param CacheState $cacheState
     * @param StaticVersion $staticVersion
     */
    public function __construct(
        private readonly FullPageCache $pageCache,
        private readonly CacheState $cacheState,
        private readonly StaticVersion $staticVersion
    ) {
    }

    /**
     * Compare with the sentinel and write it again.
     *
     * @return string|null RESULT_FLUSH, RESULT_VERSION or null (nothing happened, or cannot tell)
     */
    public function check(): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $seen = $this->pageCache->load(self::KEY);
        $current = $this->current();
        $this->save($current);
        if (!is_string($seen) || $seen === '') {
            return self::RESULT_FLUSH;
        }

        return $seen !== $current && $seen !== self::NO_VERSION && $current !== self::NO_VERSION
            ? self::RESULT_VERSION
            : null;
    }

    /**
     * A flush was handled: remember the current state.
     *
     * @return void
     */
    public function remember(): void
    {
        if ($this->isEnabled()) {
            $this->save($this->current());
        }
    }

    /**
     * Whether the full page cache type is enabled.
     *
     * @return bool
     */
    private function isEnabled(): bool
    {
        return $this->cacheState->isEnabled(FullPageCache::TYPE_IDENTIFIER);
    }

    /**
     * Current static content version (NO_VERSION when unknown).
     *
     * @return string
     */
    private function current(): string
    {
        return $this->staticVersion->get() ?? self::NO_VERSION;
    }

    /**
     * Write the sentinel entry to the page cache.
     *
     * @param string $value
     * @return void
     */
    private function save(string $value): void
    {
        $this->pageCache->save($value, self::KEY, [], self::LIFETIME);
    }
}
