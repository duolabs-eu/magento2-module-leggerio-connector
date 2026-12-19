<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Removes one page row for good: the row (its tags and copies go with it, foreign keys ON DELETE CASCADE) and the
 * fast-layer entries of its copies (PageStore, every device), as the cleanup (PageCleaner) does for many rows. Used
 * for rows the service can never accept (URL host not a store host, 422 invalid_url).
 */
class PageRemover
{
    /**
     * @param PageRepository $pageRepository
     * @param PageStore $pageStore
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly PageStore $pageStore,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The database delete may throw; a failed fast-layer removal is logged and the other entries are still removed
     * (same as PageCleaner).
     *
     * @param string $ref
     * @return void
     */
    public function remove(string $ref): void
    {
        $this->pageRepository->delete($ref);
        foreach (DeviceDetector::DEVICES as $device) {
            try {
                $this->pageStore->remove($ref, $device);
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: cannot remove a cached copy: ' . $e->getMessage());
            }
        }
    }
}
