<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\ExperimentOrders;
use DuoLabs\LeggerioConnector\Model\NonCanonicalPageCleaner;
use DuoLabs\LeggerioConnector\Model\PageCleaner;
use DuoLabs\LeggerioConnector\Model\Verify\RateLimiter;
use Psr\Log\LoggerInterface;

/**
 * greenlight_pages_clean, every 10 minutes: removes old page entries without a current copy, a bounded number per
 * run (PageCleaner), then entries whose URL does not pass the current canonical-path rule (NonCanonicalPageCleaner,
 * 0.8.1), the /greenlight/verify counters of past minutes (RateLimiter: on a quiet shop no request removes them) and
 * the split-test order totals older than ExperimentOrders::RETENTION_DAYS (0.8.9). A failure of one does not stop
 * the others.
 */
class CleanPages
{
    /**
     * @param PageCleaner $pageCleaner
     * @param NonCanonicalPageCleaner $nonCanonicalPageCleaner
     * @param LoggerInterface $logger
     * @param RateLimiter $rateLimiter
     * @param ExperimentOrders $experimentOrders
     * @param Clock $clock
     */
    public function __construct(
        private readonly PageCleaner $pageCleaner,
        private readonly NonCanonicalPageCleaner $nonCanonicalPageCleaner,
        private readonly LoggerInterface $logger,
        private readonly RateLimiter $rateLimiter,
        private readonly ExperimentOrders $experimentOrders,
        private readonly Clock $clock
    ) {
    }

    /**
     * Remove junk and non-canonical rows from the page list, old verify counters and old split-test totals.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->pageCleaner->clean();
        } finally {
            $this->quietly('non-canonical page cleanup', fn () => $this->nonCanonicalPageCleaner->clean());
            $this->quietly('verify counter cleanup', fn () => $this->rateLimiter->purgeOld());
            $this->quietly(
                'split-test order cleanup',
                fn () => $this->experimentOrders->purgeOld($this->clock->now())
            );
        }
    }

    /**
     * Run one step; a failure is logged and does not stop the next.
     *
     * @param string $what
     * @param callable $step
     * @return void
     */
    private function quietly(string $what, callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: ' . $what . ' failed: ' . $e->getMessage());
        }
    }
}
