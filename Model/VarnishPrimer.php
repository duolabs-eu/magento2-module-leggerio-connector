<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Puts pages that got a new optimized copy back into Varnish (0.8.2).
 *
 * ResultsPuller purges such a page from Varnish; this class then requests it once as an anonymous visitor (desktop,
 * and mobile too while the device split is on, like Warmer), without X-GL-Token and without the warm key: Varnish
 * misses, Magento serves the optimized copy, and Varnish stores it exactly as for a visitor (no X-GL-Ref /
 * X-GL-Submit: Magento sets them only for keyed requests, which the VCL passes and never stores). Keyed warm-up
 * requests are passed by the VCL, so without this the first visitor after the purge would fill Varnish.
 *
 * Bounded: at most MAX_PAGES pages per pull, within what is left of the pull's own time budget (ResultsPuller), never
 * more than TIME_BUDGET seconds, so pull and priming together stay within the pull budget and do not delay the
 * warm-up cron. Only URLs on a host of a store view are requested (StoreHosts, like Warmer): PageFetcher attaches the
 * shop's HTTP Basic login, which must never go to another (e.g. the old) host. Failures are only logged (one line per
 * pull); the next visitor fills Varnish then.
 */
class VarnishPrimer
{
    public const MAX_PAGES = 20;
    public const TIME_BUDGET = 20.0;

    /**
     * @param VarnishPurger $varnishPurger
     * @param PageRepository $pageRepository
     * @param PageFetcher $pageFetcher
     * @param Diagnostics $diagnostics
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param StoreHosts $storeHosts
     */
    public function __construct(
        private readonly VarnishPurger $varnishPurger,
        private readonly PageRepository $pageRepository,
        private readonly PageFetcher $pageFetcher,
        private readonly Diagnostics $diagnostics,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly StoreHosts $storeHosts
    ) {
    }

    /**
     * Request pages with a new copy through Varnish within a time budget; returns the pages requested.
     *
     * @param string[] $refs Pages just purged from Varnish
     * @param float $seconds Time left of the caller's budget (capped at TIME_BUDGET)
     * @return int Pages requested
     */
    public function prime(array $refs, float $seconds): int
    {
        $budget = min(self::TIME_BUDGET, $seconds);
        if ($refs === [] || $budget < 1 || !$this->varnishPurger->isVarnish()) {
            return 0;
        }
        $hosts = $this->storeHosts->getHosts();
        if ($hosts === null) {
            return 0;
        }
        $start = $this->clock->monotonic();
        $userAgents = [PageFetcher::DESKTOP_USER_AGENT];
        if ($this->diagnostics->getDeviceSplit() === true) {
            $userAgents[] = PageFetcher::MOBILE_USER_AGENT;
        }
        $requested = 0;
        $failed = 0;
        foreach (array_slice(array_values(array_unique($refs)), 0, self::MAX_PAGES) as $ref) {
            try {
                $row = $this->pageRepository->get((string)$ref);
            } catch (\Throwable) {
                $row = null;
            }
            $url = is_array($row) ? (string)($row['url'] ?? '') : '';
            if ($url === ''
                || $this->pageRepository->isPlaceholder((string)$ref)
                || !StoreHosts::hasHost($url, $hosts)
            ) {
                continue;
            }
            foreach ($userAgents as $userAgent) {
                $remaining = $budget - ($this->clock->monotonic() - $start);
                if ($remaining < 1) {
                    break 2;
                }
                $timeout = (int)min(PageFetcher::DEFAULT_TIMEOUT, floor($remaining));
                // No token: no feedback, no warm key; the answer is the page a visitor gets.
                $response = $this->pageFetcher->fetch($url, $userAgent, null, $timeout);
                if ($response['status'] === 0 || $response['status'] >= 500) {
                    $failed++;
                }
            }
            $requested++;
        }
        if ($failed > 0) {
            $this->logger->info(sprintf(
                'Leggerio: %d request(s) putting optimized pages back into Varnish failed; the next visitor fills it.',
                $failed
            ));
        }

        return $requested;
    }
}
