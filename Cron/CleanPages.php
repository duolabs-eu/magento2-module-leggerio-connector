<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Cron;

use DuoLabs\LeggerioConnector\Model\NonCanonicalPageCleaner;
use DuoLabs\LeggerioConnector\Model\PageCleaner;
use Psr\Log\LoggerInterface;

/**
 * greenlight_pages_clean, every 10 minutes: removes old page entries without a current copy, a bounded number per
 * run (PageCleaner), then entries whose URL does not pass the current canonical-path
 * rule (NonCanonicalPageCleaner, 0.8.1). A failure of one does not stop the other.
 */
class CleanPages
{
    /**
     * @param PageCleaner $pageCleaner
     * @param NonCanonicalPageCleaner $nonCanonicalPageCleaner
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageCleaner $pageCleaner,
        private readonly NonCanonicalPageCleaner $nonCanonicalPageCleaner,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Remove junk and non-canonical rows from the page list.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->pageCleaner->clean();
        } finally {
            try {
                $this->nonCanonicalPageCleaner->clean();
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: non-canonical page cleanup failed: ' . $e->getMessage());
            }
        }
    }
}
