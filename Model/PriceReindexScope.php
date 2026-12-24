<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Indexer\Model\Indexer\DeferredCacheContext;
use Psr\Log\LoggerInterface;

/**
 * 0.9.4: a full price or catalog rule reindex makes stale only the pages of products whose price changed.
 *
 * Both reindexes clean the cache by the generic tags cat_c, cat_p and BLOCK_HTML (CatalogRule AbstractIndexer::
 * executeFull(): clean_cache_by_tags and CacheManager::clean(); Catalog Product\Price::executeFull(): CacheContext,
 * flushed by Magento's DeferredCacheCleaner after the reindex as clean_cache_by_tags and CacheManager::clean()). Every
 * listing and product page carries them, so the nightly catalog rule run made every copy stale and deleted it
 * (stand, 24.12.2026), with the warm-up rebuilding the whole shop. While run() is active the three paths of tags into
 * the module (MarkStaleByTagsObserver, CleanCacheByTagsObserver, CacheTypeCleanPlugin) hand their tags to filter(),
 * which holds back exactly these generic tags; every other tag passes as before. After the reindex the prices are
 * read again (PriceSnapshot) and the tags cat_p_<id> of the products whose prices differ go the usual way (pages
 * stale, copies deleted: an old price is worse than a rebuild); Magento's product list and product page blocks carry
 * cat_p_<id> for every product they show, so the listings with such a product go too. Those pages are put first in
 * the warm-up queue (PageRepository::warmFirstByTags()).
 *
 * Under cron (Processor::reindexAllInvalid) Magento defers the CacheContext of every indexer until all of them ran and
 * flushes it outside this scope: CacheContextPlugin records which generic tags the run registered (Magento's own
 * registration is never changed: the built-in page cache and Varnish are cleaned by them as before), and at that flush
 * (DeferredFlushPlugin) the module ignores those that only the run registered. Magento cleans its own page cache and
 * Varnish only at that flush, maybe minutes later (the other indexers run first): a page rendered in between from the
 * old cache could be stored as a copy, so the tags the run passed on are passed on once more right after the flush. The parents of changed products (configurable, grouped, bundle) go too (PriceSnapshot::
 * withParents()).
 *
 * Fail safe, the behaviour before 0.9.4: when the prices cannot be compared (snapshot null: dimensions, row limit,
 * read error) or the reindex throws, the held generic tags are passed on as they came.
 *
 * The search index (searchRun()): the night's chain rebuilds catalogsearch_fulltext in full too, after the prices
 * (SearchReindexFlag), and Magento registers cat_c_<id> of every category for it: the menu carries all of them on
 * every page. When the flag says only prices asked for that rebuild and the prices of this process were compared,
 * those category tags (recorded at registration, like the generic ones) are ignored at Magento's flush, and the
 * module passes on instead cat_c_p_<id> (the product list of a category, on its own page only) of the categories of
 * the changed products and of their parent categories (anchor categories list their children's products): the
 * listings whose order or price filter can change. Without the flag, without a comparison, or when the rebuild
 * throws, every category tag passes as before.
 */
class PriceReindexScope
{
    /** Tags every listing / product page carries (Category::CACHE_TAG, Product::CACHE_TAG, Block::CACHE_TAG). */
    public const GENERIC_TAGS = ['cat_c', 'cat_p', 'BLOCK_HTML'];
    /**
     * Blocks that show prices but carry no product tag (security review N1 of #656): Magento's "New Products" block
     * and widget (Catalog Block\Product\NewProduct, Widget\NewWidget: only cat_p_new) and the new products RSS
     * (rss_p_new). The other core blocks with prices carry cat_p_<id> of their products (product list, CMS product
     * list widget, related / upsell, recently viewed, product page), or depend on the visitor or the cart and are not
     * in a shared copy (Reports compared products, checkout cross-sell). Sent whenever a price changed.
     */
    public const PRICE_BLOCK_TAGS = ['cat_p_new', 'rss_p_new'];
    private const PRODUCT_TAG = 'cat_p_';
    private const CATEGORY_ENTITY = 'cat_c';
    private const CATEGORY_TAG = 'cat_c_';
    private const LISTING_TAG = 'cat_c_p_';

    /**
     * @var string This process's price run (SearchReindexFlag::claim())
     */
    private string $runId = '';

    /**
     * @var int Depth of a full search reindex whose category tags are held (searchRun())
     */
    private int $searchDepth = 0;

    /**
     * @var array<string, true> cat_c_<id> registered by a held search reindex
     */
    private array $searchRegistered = [];

    /**
     * @var array<int, true> Changed products (with parents) of the price runs of this process, until Magento's flush
     */
    private array $changedIds = [];

    /**
     * @var bool A price run of this process was compared (changedIds is complete)
     */
    private bool $compared = false;

    /**
     * @var bool A price run of this process could not be compared: the search reindex passes everything
     */
    private bool $uncompared = false;

    /**
     * @var int
     */
    private int $depth = 0;

    /**
     * @var array<string, true> Generic tags held back during the run
     */
    private array $held = [];

    /**
     * @var array<string, true> Generic tags a run registered in Magento's CacheContext (CacheContextPlugin)
     */
    private array $registeredInRun = [];

    /**
     * @var array<string, true> Generic tags registered in the CacheContext outside a run (another indexer)
     */
    private array $registeredOutside = [];

    /**
     * @var int Depth of Magento's CacheContext flush (DeferredFlushPlugin)
     */
    private int $flushDepth = 0;

    /**
     * @var array<string, true> Tags passed on while Magento still defers its own clean (cron): passed on again after it
     */
    private array $afterFlush = [];

    /**
     * @var array<string, true> Of these, the tags whose pages go first in the warm-up
     */
    private array $afterFlushFirst = [];

    /**
     * @param PriceSnapshot $snapshot
     * @param StaleMarker $staleMarker
     * @param TagBuffer $tagBuffer
     * @param PageRepository $pageRepository
     * @param LoggerInterface $logger
     * @param DeferredCacheContext $deferredContext
     * @param SearchReindexFlag $searchFlag
     */
    public function __construct(
        private readonly PriceSnapshot $snapshot,
        private readonly StaleMarker $staleMarker,
        private readonly TagBuffer $tagBuffer,
        private readonly PageRepository $pageRepository,
        private readonly LoggerInterface $logger,
        private readonly DeferredCacheContext $deferredContext,
        private readonly SearchReindexFlag $searchFlag
    ) {
    }

    /**
     * @return string the id of this process's price runs (one per process)
     */
    public function runId(): string
    {
        if ($this->runId === '') {
            $this->runId = bin2hex(random_bytes(8));
        }

        return $this->runId;
    }

    /**
     * @return bool A full price / catalog rule reindex is running
     */
    public function isActive(): bool
    {
        return $this->depth > 0;
    }

    /**
     * The tags to act on now: all of them outside a run; inside, all but the generic ones (held for the end).
     *
     * @param array<int|string, mixed> $tags
     * @return list<string>
     */
    public function filter(array $tags): array
    {
        $kept = [];
        foreach ($tags as $tag) {
            if (!is_string($tag) || $tag === '') {
                continue;
            }
            if ($this->depth > 0 && in_array($tag, self::GENERIC_TAGS, true)) {
                $this->held[$tag] = true;
                continue;
            }
            // Magento's deferred flush after a run (cron): a generic tag that only the run registered is covered by
            // the tags the run passed on already.
            if ($this->flushDepth > 0 && isset($this->registeredInRun[$tag]) && !isset($this->registeredOutside[$tag])) {
                continue;
            }
            // The same for a category tag that only a held search reindex registered (replaced by cat_c_p_<id>).
            if ($this->flushDepth > 0 && isset($this->searchRegistered[$tag]) && !isset($this->registeredOutside[$tag])) {
                continue;
            }
            $kept[$tag] = true;
        }

        return array_keys($kept);
    }

    /**
     * A registration in Magento's CacheContext (CacheContextPlugin). Registrations made by the flush itself (the
     * deferred context committing what it collected) are not new.
     *
     * @param array<int|string, mixed> $tags
     * @return void
     */
    public function noteRegistered(array $tags): void
    {
        if ($this->flushDepth > 0) {
            return;
        }
        foreach ($tags as $tag) {
            if (is_string($tag) && str_starts_with($tag, self::CATEGORY_TAG) && !str_starts_with($tag, self::LISTING_TAG)) {
                $this->noteCategoryTag($tag);
            }
            if (is_string($tag) && in_array($tag, self::GENERIC_TAGS, true)) {
                if ($this->depth > 0) {
                    $this->registeredInRun[$tag] = true;
                    $this->held[$tag] = true; // released (or replaced) at the end of this run, like a direct clean
                } else {
                    $this->registeredOutside[$tag] = true;
                }
            }
        }
    }

    /**
     * CacheContext::registerEntities() (CacheContextPlugin): Magento makes them <tag>_<id>.
     *
     * @param string $cacheTag
     * @param array<int|string, mixed> $ids
     * @return void
     */
    public function noteEntities(string $cacheTag, array $ids): void
    {
        if ($this->flushDepth > 0 || $cacheTag !== self::CATEGORY_ENTITY) {
            return;
        }
        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && $id !== '')) {
                $this->noteCategoryTag(self::CATEGORY_TAG . $id);
            }
        }
    }

    /**
     * @param string $tag
     * @return void
     */
    private function noteCategoryTag(string $tag): void
    {
        if ($this->searchDepth > 0) {
            $this->searchRegistered[$tag] = true;
        } else {
            $this->registeredOutside[$tag] = true; // another indexer asked for it: it acts
        }
    }

    /**
     * Magento's flush of the CacheContext (DeferredFlushPlugin); the record is cleared once nothing is deferred.
     *
     * @param callable $flush
     * @param callable $stillDeferred returns true while an outer deferral is still collecting
     * @return mixed
     */
    public function flushing(callable $flush, callable $stillDeferred): mixed
    {
        $this->flushDepth++;
        try {
            return $flush();
        } finally {
            $this->flushDepth--;
            if ($this->flushDepth === 0 && !$stillDeferred()) {
                $this->registeredInRun = [];
                $this->registeredOutside = [];
                $this->searchRegistered = [];
                $this->changedIds = [];
                $this->compared = false;
                $this->uncompared = false;
                // Magento has cleaned its page cache / Varnish only now: a page rendered in between from the old
                // cache (warm-up, visitor) and stored as a copy is made stale again.
                $again = array_keys($this->afterFlush);
                $first = array_keys($this->afterFlushFirst);
                $this->afterFlush = [];
                $this->afterFlushFirst = [];
                if ($again !== []) {
                    $this->send($again, false);
                    if ($first !== []) {
                        $this->warmFirst($first);
                    }
                }
            }
        }
    }

    /**
     * Run a full reindex with the generic tags held back; a nested run is part of the outer one.
     *
     * @param callable $reindex
     * @return mixed what $reindex returns
     */
    public function run(callable $reindex): mixed
    {
        if ($this->depth > 0) {
            return $reindex();
        }
        $this->searchFlag->claim($this->runId());
        $before = $this->snapshot->take();
        if ($before === null) {
            $this->uncompared = true;

            return $reindex(); // not comparable: the tags pass as before 0.9.4
        }
        $this->depth++;
        $this->held = [];
        $done = false;
        try {
            $result = $reindex();
            $done = true;

            return $result;
        } finally {
            $this->depth--;
            $held = array_keys($this->held);
            $this->held = [];
            if ($held !== []) {
                $this->release($held, $done ? $before : null);
            } else {
                $this->uncompared = true; // nothing held, nothing compared: the changed products are not known
            }
        }
    }

    /**
     * A full rebuild of the search index (SearchReindexPlugin). $priceOnly: SearchReindexFlag::consume().
     *
     * @param callable $reindex
     * @param bool $priceOnly
     * @return mixed what $reindex returns
     */
    public function searchRun(callable $reindex, bool $priceOnly): mixed
    {
        if ($this->searchDepth > 0) {
            return $reindex();
        }
        $why = !$priceOnly ? null : ($this->uncompared ? 'prices of this run not compared' : (!$this->compared
            ? 'no compared price reindex in this process' : null));
        if (!$priceOnly || $why !== null) {
            if ($why !== null) {
                $this->logger->info('Leggerio: search reindex: every category tag passes (' . $why . ')');
            }

            return $reindex();
        }
        try {
            $categories = $this->snapshot->categoriesOf(array_keys($this->changedIds));
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read the categories of changed products: ' . $e->getMessage());

            return $reindex();
        }
        // Used once: a later rebuild in a long-lived process never reuses these products.
        $this->changedIds = [];
        $this->compared = false;
        $this->searchDepth++;
        $done = false;
        try {
            $result = $reindex();
            $done = true;

            return $result;
        } finally {
            $this->searchDepth--;
            if (!$done) {
                // A failed rebuild: what it registered acts, as before 0.9.4.
                $registered = array_keys($this->searchRegistered);
                $this->searchRegistered = [];
                if ($registered !== []) {
                    $this->send($registered);
                }
            } else {
                $tags = array_map(static fn (int $id): string => self::LISTING_TAG . $id, $categories);
                $this->logger->info(sprintf(
                    'Leggerio: search reindex: its category tags replaced by the product lists of %d categories',
                    count($tags)
                ));
                if ($tags !== []) {
                    $this->send($tags);
                }
            }
        }
    }

    /**
     * Pass on the tags of the changed products, or the held generic tags when the prices cannot be compared.
     *
     * @param list<string> $held
     * @param array<int, string>|null $before
     * @return void
     */
    private function release(array $held, ?array $before): void
    {
        $after = $before === null ? null : $this->snapshot->take();
        if ($after === null) {
            $this->uncompared = true;
            $this->send($held);

            return;
        }
        $changed = PriceSnapshot::changed($before, $after);
        try {
            $ids = $this->snapshot->withParents($changed);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read the parents of changed products: ' . $e->getMessage());
            $this->uncompared = true;
            $this->send($held);

            return;
        }
        $this->compared = true;
        $this->changedIds += array_fill_keys($ids, true);
        $tags = array_map(static fn (int $id): string => self::PRODUCT_TAG . $id, $ids);
        $this->logger->info(sprintf(
            'Leggerio: price reindex: %d products changed price (%d pages tags with parents)',
            count($changed),
            count($tags)
        ));
        if ($tags === []) {
            return;
        }
        $tags = array_merge($tags, self::PRICE_BLOCK_TAGS);
        $this->send($tags);
        $this->warmFirst($tags);
        if ($this->deferredContext->isActive()) {
            $this->afterFlushFirst += array_fill_keys($tags, true);
        }
    }

    /**
     * @param list<string> $tags
     * @return void
     */
    private function warmFirst(array $tags): void
    {
        try {
            $this->pageRepository->warmFirstByTags($tags);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot put the changed products first in the warm-up: ' . $e->getMessage());
        }
    }

    /**
     * @param list<string> $tags
     * @param bool $again pass them on again after Magento's deferred clean, when one is still to come (cron)
     * @return void
     */
    private function send(array $tags, bool $again = true): void
    {
        if ($again && $this->deferredContext->isActive()) {
            $this->afterFlush += array_fill_keys($tags, true);
        }
        try {
            $this->staleMarker->addTags($tags);
            $this->tagBuffer->addTags($tags);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot collect price reindex tags: ' . $e->getMessage());
        }
    }
}
