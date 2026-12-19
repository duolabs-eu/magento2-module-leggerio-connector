<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Explicit purge of optimized copies (greenlight:purge, the admin "Purge Greenlight copies" button, the panel
 * command "purge"): the copies are deleted from the table and the fast layer, for real. Their pages become "stale",
 * so the warm-up or the next visitor orders new copies. Generation + 1 and "stale" are one UPDATE
 * (PageRepository::invalidateBy*(), bumpAllGenerations() for everything) made before the copies are deleted: a
 * result processed meanwhile is rejected.
 */
class CopyPurger
{
    /**
     * @param CopyStore $copyStore
     * @param PageRepository $pageRepository
     */
    public function __construct(
        private readonly CopyStore $copyStore,
        private readonly PageRepository $pageRepository
    ) {
    }

    /**
     * Mark every page stale and delete all copies; returns the number of copies deleted.
     *
     * @return int Copies deleted
     */
    public function purgeAll(): int
    {
        // Generation + 1 and "stale" for every page in one UPDATE, before the copies are deleted.
        $this->pageRepository->bumpAllGenerations();

        return $this->copyStore->deleteAll();
    }

    /**
     * Invalidate the pages with these cache tags and delete their copies.
     *
     * @param string[] $tags Page cache tags
     * @return int Pages whose copies were deleted
     */
    public function purgeTags(array $tags): int
    {
        $this->pageRepository->invalidateByTags($tags);

        return $this->copyStore->deleteByTags($tags);
    }

    /**
     * Invalidate the pages with these exact URLs and delete their copies.
     *
     * @param string[] $urls Absolute URLs exactly as the pages were submitted
     * @return int Copies deleted
     */
    public function purgeUrls(array $urls): int
    {
        $refs = [];
        foreach ($urls as $url) {
            if (is_string($url) && trim($url) !== '') {
                foreach ($this->pageRepository->findRefsByUrl($url) as $ref) {
                    $refs[$ref] = true;
                }
            }
        }
        if ($refs === []) {
            return 0;
        }
        $refs = array_map('strval', array_keys($refs));
        $this->pageRepository->invalidateByRefs($refs);

        return $this->copyStore->deleteByRefs($refs);
    }
}
