<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Fills the warm-up queue (greenlight_page rows in "pending" / "stale") and starts warm-up runs.
 *
 * URLs whose host is not a host of a store view (StoreHosts) are not added: the warm-up would only remove them
 * again. When the hosts cannot be read, URLs are added as before (the warm-up does not run without them).
 * "resubmit_all" only marks rows stale; the warm-up (Warmer) removes the rows of other hosts instead of sending them.
 */
class WarmupQueue
{
    /**
     * @param PageRepository $pageRepository
     * @param WarmupTargets $warmupTargets
     * @param SitemapReader $sitemapReader
     * @param WarmupState $warmupState
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param StoreHosts $storeHosts
     */
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly WarmupTargets $warmupTargets,
        private readonly SitemapReader $sitemapReader,
        private readonly WarmupState $warmupState,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger,
        private readonly StoreHosts $storeHosts
    ) {
    }

    /**
     * Sitemap URLs of all active store views (store base URLs for store views without a sitemap) as "pending".
     *
     * @return int Pages added
     */
    public function seedFromSitemaps(): int
    {
        $targets = $this->warmupTargets->collect();
        $urls = [];
        foreach ($targets['sitemaps'] as $sitemap) {
            foreach ($this->sitemapReader->read($sitemap) as $url) {
                $urls[$url] = null;
            }
        }
        foreach ($targets['urls'] as $url) {
            $urls[$url] = null;
        }

        return $this->seed($urls);
    }

    /**
     * Absolute URLs; "/path" is resolved against the host of the default store view, "path" against its base URL.
     *
     * @param array<int|string,mixed> $urls
     * @return int Pages added
     */
    public function seedUrls(array $urls): int
    {
        $resolved = [];
        foreach ($urls as $url) {
            if (!is_string($url) || trim($url) === '') {
                continue;
            }
            $absolute = $this->absolute(trim($url));
            if ($absolute !== null) {
                $resolved[$absolute] = null;
            }
        }

        return $this->seed($resolved);
    }

    /**
     * Every known page becomes "stale" and is warmed again ("resubmit_all", full cache flush).
     *
     * @return int Pages changed
     */
    public function resubmitAll(): int
    {
        $changed = $this->pageRepository->markAllStale();
        $this->warmupState->start($this->pageRepository->countWarmQueue(true));

        return $changed;
    }

    /**
     * Absolute URL of a URL or path (on the default store view's base URL); null when not usable.
     *
     * @param string $url
     * @return string|null
     */
    public function absolute(string $url): ?string
    {
        if (preg_match('#^https?://[^\s/]+#i', $url)) {
            return $url;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $url) || str_starts_with($url, '//')) {
            return null;
        }
        try {
            $base = (string)$this->storeManager->getDefaultStoreView()?->getBaseUrl(UrlInterface::URL_TYPE_LINK);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot resolve the store base URL: ' . $e->getMessage());

            return null;
        }
        if ($base === '') {
            return null;
        }
        if (!str_starts_with($url, '/')) {
            return rtrim($base, '/') . '/' . $url;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- splits the string only, no request
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $origin . $url;
    }

    /**
     * Add the URLs on store hosts as pending pages and start the warm-up progress.
     *
     * @param array<string,int|null> $urls
     * @return int
     */
    private function seed(array $urls): int
    {
        $hosts = $this->storeHosts->getHosts();
        if ($hosts !== null) {
            $urls = array_filter(
                $urls,
                static fn ($url): bool => StoreHosts::hasHost((string)$url, $hosts),
                ARRAY_FILTER_USE_KEY
            );
        }
        $added = $this->pageRepository->seedPending($urls);
        if ($added > 0) {
            $this->warmupState->start($added);
        }

        return $added;
    }
}
