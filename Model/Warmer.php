<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\App\MaintenanceMode;
use Psr\Log\LoggerInterface;

/**
 * Warm-up cron: requests up to N "pending" (and "stale") pages of the own shop as an anonymous visitor, so they
 * pass the normal path (page cache, submission). One run at a time (lock), 40 s budget per run. Order: home page,
 * categories, CMS pages, products (PageRepository::fetchWarmBatch), so after a full cache flush the stale copies
 * are refreshed most visible first and N per run, not all at once.
 *
 * The requests carry a short-lived X-GL-Token; with the built-in cache the shop answers with X-GL-Ref / X-GL-Submit,
 * which tells the cron what happened to the page. Behind Varnish the answer carries them only once the VCL snippet of
 * 0.8.2 is installed (the request also carries the warm key, X-GL-Warm, and is passed uncached; VarnishWarmKey).
 *
 * A page that needs a copy (stale or pending) but is still answered from Varnish never reaches Magento, so no copy
 * would be ordered until Varnish drops the entry by itself (up to a day; seen after "purge all copies" and after a
 * slower copy was withdrawn, whose optimized HTML Varnish kept serving). Such a page is purged from Varnish by its
 * own tag, so the next warm-up request reaches the shop and orders the copy.
 *
 * A row whose URL has a query is warmed only while a visitor caused a submission of it within the cleanup
 * age (last_seen_at, PageRepository::fetchWarmBatch()); sitemap placeholders and rows without a query are always
 * warmed. Rows answered path-ignored are removed (logged per row at info, and as a count per run at notice); a
 * failed rewrite lookup (path-unknown) is not an answer: the row stays and is tried again.
 *
 * Foreign hosts (0.4.10): a row whose URL host is not a host of an active store view's base URL (StoreHosts; e.g.
 * rows of the old domain after the site moved) is never requested: it is removed with its copies (PageRemover) and
 * counted in one notice per run. When the store hosts cannot be read the run does nothing.
 *
 * No feedback (0.8.1; behind Varnish without the 0.8.2 snippet): the answer carries no X-GL-Ref / X-GL-Submit, so the
 * warm-up cannot see whether the request ordered a copy. A real (not placeholder) pending or stale row answered without
 * feedback is purged from Varnish (so its next request reaches Magento) and kept out of the warm-up for a growing
 * back-off (NO_FEEDBACK_BACKOFF: 1 min, so that the next run renders the purged page as before, then 1 h, 6 h, 24 h;
 * counted in greenlight_page.warm_misses); the next feedback-less answer after the last back-off marks it not warmable
 * (NO_FEEDBACK_MAX warm-ups in all), so it leaves the queue until a submission (a visitor's render, greenlight:submit)
 * writes the row again, which resets the counter and the flag. A render that does order the copy moves the row to
 * "submitted" (PageRepository::recordWarmMiss() only counts a row that is still pending or stale). Before 0.8.1 such a
 * row was moved to the end of the queue and requested (and purged) every minute without end (seen 11.12.2026: about
 * 2.8k renders a day per URL).
 */
class Warmer
{
    public const LOCK_NAME = 'greenlight_warm';
    public const TIME_BUDGET = 40.0;
    /**
     * 0.8.11: the first run of a warm-up requests at least this many pages, whatever Pages per Minute says (home
     * page, one category, one product: SeedPriority), or as many as there are typed pending rows (several store
     * views: a home page each), at most FIRST_RUN_MAX; later runs use the setting.
     */
    public const FIRST_RUN_PAGES = 3;
    /**
     * 0.9.1 (owner: a result within minutes of the install): during the shop's first warm-up a run requests up to
     * this many pages while the shop answers fast, i.e. the 95th percentile of this run's response times stays at or
     * under FAST_RESPONSE seconds; once it does not, the run stops at Pages per Minute. Later warm-ups use the
     * setting only.
     */
    public const FIRST_WARMUP_PAGES = 30;
    public const FAST_RESPONSE = 1.0;
    public const FIRST_RUN_MAX = 20;
    /**
     * Back-off for a page answered "no-tags" (page cache hit without cache tags, nothing sent): requesting it
     * again before the page cache entry expires gives the same answer, so it waits this long before the next warm-up
     * request and does not keep the warm-up from finishing meanwhile.
     */
    public const NO_TAGS_RETRY_AFTER = 3600;
    /**
     * Back-off of a real pending / stale row after its 1st to 4th warm-up answered without feedback (Varnish): 1 min
     * (the page was just purged from Varnish; the next run renders it, as before 0.8.1), then 1 h, 6 h, 24 h.
     */
    public const NO_FEEDBACK_BACKOFF = [60, 3600, 21600, 86400];
    /** The feedback-less warm-up after the last back-off (the 5th in a row) marks the row not warmable. */
    public const NO_FEEDBACK_MAX = 5;
    /**
     * Rows due within this many seconds still keep an active warm-up running (PageRepository::countWarmQueue()): the
     * short first no-feedback step must not end it before the purged pages are rendered.
     */
    public const QUEUE_DUE_WITHIN = 300;
    /**
     * 0.9.0: a page the shop refuses (401/403/429 after the local route, e.g. Cloudflare in front of the shop) is not
     * marked failed: it waits this long and is requested again; the run stops after BLOCKED_STOP such answers in a
     * row so a refusing shop gets only a few requests per run.
     */
    public const BLOCKED_RETRY_AFTER = 1800;
    public const BLOCKED_STOP = 3;
    public const BLOCKED_STATUSES = [401, 403, 429];

    /**
     * Pages answered "no-tags" in the current run (logged once per run, not per page).
     *
     * @var int
     */
    private int $noTags = 0;

    /**
     * Rows removed as not canonical (path-ignored) in the current run (one notice per run).
     *
     * @var int
     */
    private int $pathIgnored = 0;

    /**
     * Rows removed because their URL host is not a store host, in the current run (one notice per run).
     *
     * @var int
     */
    private int $foreignHost = 0;

    /**
     * Pages refused by the shop (401/403/429) in the current run, and how many of them in a row.
     *
     * @var int
     */
    private int $blocked = 0;

    /**
     * @var int
     */
    private int $blockedInRow = 0;

    /**
     * First refusal of the current run: status, route and whether Cloudflare answered (one log line per run).
     *
     * @var array{status: int, route: string, cloudflare: bool}|null
     */
    private ?array $blockedFirst = null;

    /**
     * @param Config $config
     * @param PageRepository $pageRepository
     * @param PageFetcher $pageFetcher
     * @param AccessToken $accessToken
     * @param WarmupState $warmupState
     * @param Diagnostics $diagnostics
     * @param LockManagerInterface $lockManager
     * @param Clock $clock
     * @param LicenceState $licenceState
     * @param LoggerInterface $logger
     * @param VarnishPurger $varnishPurger
     * @param StoreHosts $storeHosts
     * @param PageRemover $pageRemover
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly Config $config,
        private readonly PageRepository $pageRepository,
        private readonly PageFetcher $pageFetcher,
        private readonly AccessToken $accessToken,
        private readonly WarmupState $warmupState,
        private readonly Diagnostics $diagnostics,
        private readonly LockManagerInterface $lockManager,
        private readonly Clock $clock,
        private readonly LicenceState $licenceState,
        private readonly LoggerInterface $logger,
        private readonly VarnishPurger $varnishPurger,
        private readonly StoreHosts $storeHosts,
        private readonly PageRemover $pageRemover,
        private readonly MaintenanceMode $maintenanceMode
    ) {
    }

    /**
     * Run one warm-up batch when origin delivery and the licence are active; returns a report.
     *
     * @return array{requested: int, skipped: string|null}
     */
    public function run(): array
    {
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            return ['requested' => 0, 'skipped' => 'origin delivery is not active'];
        }
        if (!$this->licenceState->isActive()) {
            return ['requested' => 0, 'skipped' => 'the licence is not active'];
        }
        $limit = $this->config->getWarmupPagesPerMinute();
        if ($limit <= 0) {
            return ['requested' => 0, 'skipped' => 'warm-up is switched off (pages per minute = 0)'];
        }
        // 0.9.1 (stand 20.12): in maintenance mode the shop answers 503 to everybody (or the CDN refuses the request),
        // which only sends pages into the back-off; the warm-up waits until the shop is open again.
        if ($this->maintenanceMode->isOn()) {
            return ['requested' => 0, 'skipped' => 'the shop is in maintenance mode'];
        }
        $hosts = $this->storeHosts->getHosts();
        if ($hosts === null) {
            return ['requested' => 0, 'skipped' => 'the hosts of the store views cannot be read'];
        }
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return ['requested' => 0, 'skipped' => 'another warm-up run is in progress'];
        }
        try {
            return ['requested' => $this->warm($limit, $hosts), 'skipped' => null];
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * Request the next due pages within the limit and time budget; returns the pages requested.
     *
     * @param int $limit
     * @param string[] $hosts Store hosts (StoreHosts::getHosts())
     * @return int Pages requested
     */
    private function warm(int $limit, array $hosts): int
    {
        $start = $this->clock->monotonic();
        $state = $this->warmupState->get();
        $includeStale = $this->config->isRewarmOnChange() || $state['active'];
        if ($state['active'] && $state['done'] === 0 && $limit < self::FIRST_RUN_MAX) {
            $typed = min(self::FIRST_RUN_MAX, $this->pageRepository->countTypedPending());
            $limit = max($limit, self::FIRST_RUN_PAGES, $typed);
        }
        // The limit a slow shop falls back to: the setting, or the first run's typed pages (review 0.9.1).
        $setLimit = $limit;
        $boost = $state['active'] && ($state['first'] ?? false) && $limit < self::FIRST_WARMUP_PAGES;
        if ($boost) {
            $limit = self::FIRST_WARMUP_PAGES;
        }
        $seenSince = $this->clock->now() - $this->config->getCleanupDays() * 86400;
        $rows = $this->pageRepository->fetchWarmBatch($limit, $includeStale, $seenSince);
        if ($rows === []) {
            // Rows waiting for the 1-minute no-feedback step are due a little after this run starts (deferred from
            // their request time): an active warm-up keeps running for them (with "Rewarm on change" off only an
            // active warm-up requests stale rows).
            if (!$state['active']
                || $this->pageRepository->countWarmQueue($includeStale, $seenSince, self::QUEUE_DUE_WITHIN) === 0
            ) {
                $this->warmupState->finish();
            }

            return 0;
        }

        $token = $this->accessToken->issue(AccessToken::PURPOSE_WARM);
        $mobileToo = $this->diagnostics->getApplication() === Diagnostics::APPLICATION_VARNISH
            && $this->diagnostics->getDeviceSplit() === true;
        $requested = 0;
        $times = [];
        $this->noTags = 0;
        $this->pathIgnored = 0;
        $this->foreignHost = 0;
        $this->blocked = 0;
        $this->blockedInRow = 0;
        $this->blockedFirst = null;
        foreach ($rows as $row) {
            if ($this->blockedInRow >= self::BLOCKED_STOP) {
                break;
            }
            // First warm-up: beyond the setting only while the shop answers fast.
            if ($boost && $requested >= $setLimit && !self::isFast($times)) {
                break;
            }
            if (!StoreHosts::hasHost((string)$row['url'], $hosts)) {
                $this->removeForeign($row);
                continue;
            }
            if (NonHtmlUrl::is((string)$row['url'])) {
                // Seeded by an older version from the sitemap (a PDF): not a page, removed without a request.
                $this->removeNonHtml($row);
                continue;
            }
            $remaining = self::TIME_BUDGET - ($this->clock->monotonic() - $start);
            if ($remaining < 1) {
                break;
            }
            $timeout = (int)min(PageFetcher::DEFAULT_TIMEOUT, floor($remaining));
            $fetchStart = $this->clock->monotonic();
            $response = $this->pageFetcher->fetch($row['url'], PageFetcher::DESKTOP_USER_AGENT, $token, $timeout);
            // Only a page answer counts as fast: a quick error must not raise the warm-up (review 0.9.1).
            $times[] = $response['status'] === 200 ? $this->clock->monotonic() - $fetchStart : INF;
            $requested++;
            $this->apply($row, $response);

            if ($mobileToo && $response['status'] === 200) {
                $remaining = self::TIME_BUDGET - ($this->clock->monotonic() - $start);
                if ($remaining >= 1) {
                    $this->pageFetcher->fetch(
                        $row['url'],
                        PageFetcher::MOBILE_USER_AGENT,
                        $token,
                        (int)min(PageFetcher::DEFAULT_TIMEOUT, floor($remaining))
                    );
                }
            }
        }
        if ($this->noTags > 0) {
            $this->logger->info(sprintf(
                'Leggerio: warm-up: %d page(s) came from the page cache without cache tags and were not sent;'
                . ' they are sent on their next uncached render (page cache entry expired or cleaned); the warm-up'
                . ' requests them again in %d min.',
                $this->noTags,
                intdiv(self::NO_TAGS_RETRY_AFTER, 60)
            ));
        }

        if ($this->blocked > 0 && $this->blockedFirst !== null) {
            $this->logger->warning(sprintf(
                'Leggerio: the shop refuses warm-up requests: HTTP %d%s (%s route); %d page(s) wait %d min and are'
                . ' requested again, not marked failed.%s',
                $this->blockedFirst['status'],
                $this->blockedFirst['cloudflare'] ? ' from Cloudflare' : '',
                $this->blockedFirst['route'],
                $this->blocked,
                intdiv(self::BLOCKED_RETRY_AFTER, 60),
                $this->blockedFirst['route'] === 'public'
                    ? ' The local web server cannot be used (see "Warm Up Through the Local Web Server").'
                    : ''
            ));
        }

        if ($this->pathIgnored > 0) {
            $this->logger->notice(sprintf(
                'Leggerio: warm-up removed %d page entr%s that are not canonical storefront URLs.',
                $this->pathIgnored,
                $this->pathIgnored === 1 ? 'y' : 'ies'
            ));
        }

        if ($this->foreignHost > 0) {
            $this->logger->notice(sprintf(
                'Leggerio: warm-up removed %d page entr%s whose URL host is not a host of a store view (%s).',
                $this->foreignHost,
                $this->foreignHost === 1 ? 'y' : 'ies',
                implode(', ', $hosts)
            ));
        }

        if ($state['active']) {
            $this->warmupState->advance($requested);
            if ($this->pageRepository->countWarmQueue($includeStale, $seenSince, self::QUEUE_DUE_WITHIN) === 0) {
                $this->warmupState->finish();
            }
        }

        return $requested;
    }

    /**
     * Whether the 95th percentile of the response times is at most FAST_RESPONSE seconds (none: fast).
     *
     * @param float[] $times Seconds
     * @return bool
     */
    private static function isFast(array $times): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        if ($times === []) {
            return true;
        }
        sort($times);

        return $times[(int)ceil(0.95 * count($times)) - 1] <= self::FAST_RESPONSE;
    }

    /**
     * Remove a row whose URL is a file, not a page (NonHtmlUrl). A failed delete is logged; the row is tried again.
     *
     * @param array<string,mixed> $row
     * @return void
     */
    private function removeNonHtml(array $row): void
    {
        try {
            $this->pageRemover->remove((string)$row['ref']);
            $this->logger->info(sprintf(
                'Leggerio: %s is a file, not a page; removed from the page list.',
                LogUrl::strip($row['url'])
            ));
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Leggerio: cannot remove %s (a file, not a page): %s',
                LogUrl::strip($row['url']),
                $e->getMessage()
            ));
        }
    }

    /**
     * Remove a row whose host is not a store host (the service would refuse it).
     *
     * A row of another host (e.g. the old domain): the service refuses it (422 invalid_url), so it is removed instead
     * of requested. A failed delete is logged; the row is tried again (and removed by the cleanup).
     *
     * @param array<string,mixed> $row
     * @return void
     */
    private function removeForeign(array $row): void
    {
        try {
            $this->pageRemover->remove((string)$row['ref']);
            $this->foreignHost++;
            $this->logger->info(sprintf(
                'Leggerio: %s is not on a host of a store view, removed from the page list.',
                LogUrl::strip($row['url'])
            ));
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Leggerio: cannot remove %s (not on a host of a store view): %s',
                LogUrl::strip($row['url']),
                $e->getMessage()
            ));
        }
    }

    /**
     * Update the warmed row from the shop's answer.
     *
     * @param array<string,mixed> $row
     * @param array{status:int,headers:array<string,string>,error:string|null,route?:string} $response
     * @return void
     */
    public function apply(array $row, array $response): void
    {
        $ref = (string)$row['ref'];
        $placeholder = $this->pageRepository->isPlaceholder($ref);
        $status = $response['status'];

        $by = PageFetcher::isCloudflare($response['headers']) ? 'cloudflare' : null;
        if ($status !== 200 && $status !== 404 && $status !== 410) {
            $this->recordError($status, (string)$row['url'], $by);
        }
        if ($status === 200) {
            $this->blockedInRow = 0;
        }
        if ($status === 0 || $status >= 500) {
            $this->logger->warning(sprintf(
                'Leggerio: warm-up request to %s failed: %s',
                LogUrl::strip($row['url']),
                $response['error'] ?? 'HTTP ' . $status
            ));
            $this->pageRepository->touch($ref);

            return;
        }
        $submit = $response['headers'][strtolower(OriginDelivery::HEADER_SUBMIT)] ?? null;
        if ($status === 200 && $row['state'] === PageRepository::STATE_GONE) {
            // 0.8.6: the page is back. It continues as a pending row, so every outcome below (copy current, no
            // feedback, sent) handles it like any other page.
            $this->pageRepository->markPendingFromGone($ref);
            $row['state'] = PageRepository::STATE_PENDING;
        }
        if ($status === 200 && NonHtmlUrl::isNonHtmlType($response['headers']['content-type'] ?? null)) {
            // A file under a page-like URL (a PDF served by a controller): not a page, nothing to send or measure.
            $this->removeNonHtml($row);

            return;
        }
        if ($status === 200 && $submit === OriginDelivery::OUTCOME_NOT_CACHEABLE) {
            // Not a page (any more): an AJAX answer or robots.txt registered by module 0.2, a page that became
            // private. Nothing to warm and nothing to report as failed; a real page registers itself again.
            $this->logger->info(
                sprintf(
                    'Leggerio: %s is not a cacheable page, removed from the page list.',
                    LogUrl::strip($row['url'])
                )
            );
            $this->pageRepository->delete($ref);

            return;
        }
        if ($status === 404 || $status === 410) {
            // 0.8.6: the shop does not have the page (any more): not a failure, kept out of the error count and
            // asked again in a week or after an invalidation; a 200 then brings it back (prod: a CMS page switched
            // off).
            $this->logger->info(sprintf(
                'Leggerio: %s answers HTTP %d; the page is marked gone and checked again later.',
                LogUrl::strip($row['url']),
                $status
            ));
            $this->pageRepository->markGoneAtGeneration($ref, $this->clock->now(), (int)($row['generation'] ?? 0));

            return;
        }
        if (in_array($status, self::BLOCKED_STATUSES, true)) {
            // 0.9.0: refused by the shop (a CDN or firewall in front of it): not the page's fault, so not "failed".
            $this->blocked++;
            $this->blockedInRow++;
            $this->blockedFirst ??= [
                'status' => $status,
                'route' => (string)($response['route'] ?? 'public'),
                'cloudflare' => $by !== null,
            ];
            $this->pageRepository->deferWarmup($ref, self::BLOCKED_RETRY_AFTER);

            return;
        }
        if ($status !== 200 || $submit === PageSubmitter::OUTCOME_TOO_LARGE) {
            // Without this line a page turns "failed" with no trace of why (seen with 0.3.2).
            $this->logger->warning(sprintf(
                'Leggerio: warm-up of %s gave no copy (%s); the page is marked failed.',
                LogUrl::strip($row['url']),
                $status !== 200 ? 'HTTP ' . $status : (string)$submit
            ));
            // Guarded: an invalidation during the request (generation raised) keeps the row stale.
            $generation = (int)($row['generation'] ?? 0);
            $this->pageRepository->markFailedAtGeneration($ref, $this->clock->now(), $generation);

            return;
        }
        if ($submit === PageSubmitter::OUTCOME_QUERY_IGNORED) {
            // The row's URL has a query parameter that does not make a page (recorded before the allow-list of
            // query parameters, a sitemap URL with junk, or a parameter removed from the list): it can never be
            // submitted.
            $this->logger->info(sprintf(
                'Leggerio: %s has a query parameter that is not significant, removed from the page list.',
                LogUrl::strip($row['url'])
            ));
            $this->pageRepository->delete($ref);

            return;
        }
        if ($submit === PageSubmitter::OUTCOME_PATH_UNKNOWN) {
            // The rewrite lookup failed (database error): unknown, not "not canonical". Kept, tried again later.
            $this->pageRepository->touch($ref);

            return;
        }
        if ($submit === PageSubmitter::OUTCOME_PATH_IGNORED) {
            $this->pathIgnored++;
            // Not a canonical URL (path parameters, other case or encoding, recorded before the rule, or
            // a sitemap URL without a URL rewrite): it can never be submitted.
            $this->logger->info(sprintf(
                'Leggerio: %s is not a canonical storefront URL (no URL rewrite, home page or listed path), removed'
                . ' from the page list.',
                LogUrl::strip($row['url'])
            ));
            $this->pageRepository->delete($ref);

            return;
        }
        if ($submit === PageSubmitter::OUTCOME_NO_TAGS) {
            $this->noTags++;
        }
        $answeredRef = $response['headers'][strtolower(OriginDelivery::HEADER_REF)] ?? null;
        if ($answeredRef === null || $answeredRef === '') {
            // No feedback (served by Varnish or another cache in front of Magento).
            if ($placeholder) {
                $this->pageRepository->delete($ref);
            } elseif (in_array($row['state'], [PageRepository::STATE_STALE, PageRepository::STATE_PENDING], true)) {
                $this->noFeedback($row);
            } else {
                $this->pageRepository->touch($ref);
            }

            return;
        }
        if ($answeredRef !== $ref) {
            // The anonymous request is another page cache entry; that one is handled by the request itself.
            if ($placeholder && $submit === PageSubmitter::OUTCOME_NO_TAGS) {
                // Nothing was sent (page cache hit without tags), so no real row replaces the placeholder:
                // deleting it would drop the page from the warm-up queue until the next sitemap import. Asked again
                // only after the back-off: until the page cache entry expires the answer stays "no-tags".
                $this->pageRepository->deferWarmup($ref, self::NO_TAGS_RETRY_AFTER);
            } elseif ($placeholder) {
                $this->pageRepository->delete($ref);
            } else {
                $this->pageRepository->markNotWarmable($ref);
            }

            return;
        }
        if ($submit === OriginDelivery::OUTCOME_HIT || $submit === PageSubmitter::OUTCOME_UNCHANGED) {
            // A current copy exists: nothing to warm (a stale copy or page is submitted instead, "refresh").
            if (in_array($row['state'], [PageRepository::STATE_STALE, PageRepository::STATE_PENDING], true)) {
                $this->pageRepository->markReady($ref, $this->clock->now(), (int)($row['generation'] ?? 0));
            }

            return;
        }
        if ($submit === PageSubmitter::OUTCOME_NO_TAGS) {
            // A known page without stored tags answered from the page cache (e.g. repaired by MarkUntaggedPagesStale):
            // same back-off as a placeholder.
            $this->pageRepository->deferWarmup($ref, self::NO_TAGS_RETRY_AFTER);
        } elseif ($submit !== PageSubmitter::OUTCOME_SCHEDULED) {
            // Any other reason not to send now (recent-submit, in-flight, new-page-limit, ...) is temporary: the row
            // moves to the end of the queue and is tried again.
            $this->pageRepository->touch($ref);
        }
    }

    /**
     * Handle a row answered without feedback: purge it from Varnish, back off or mark it not warmable.
     *
     * A real pending / stale row answered without feedback (see the class comment): purge it from Varnish once per
     * warm-up, then back off or, after the last back-off, mark it not warmable.
     *
     * @param array<string,mixed> $row
     * @return void
     */
    private function noFeedback(array $row): void
    {
        $ref = (string)$row['ref'];
        $misses = max(0, (int)($row['warm_misses'] ?? 0)) + 1;
        if ($this->varnishPurger->purgePages([$ref]) !== []) {
            $this->logger->info(sprintf(
                'Leggerio: %s needs a new copy but was answered from Varnish; purged it there.',
                LogUrl::strip($row['url'])
            ));
        }
        if ($misses >= self::NO_FEEDBACK_MAX) {
            if ($this->pageRepository->recordWarmMiss($ref, $misses, null)) {
                $this->logger->notice(sprintf(
                    'Leggerio: %s gave no feedback to %d warm-ups in a row (answered by a cache in front of Magento,'
                    . ' or not sent); the warm-up leaves it until the page is sent again.',
                    LogUrl::strip($row['url']),
                    $misses
                ));
            }

            return;
        }
        $this->pageRepository->recordWarmMiss($ref, $misses, self::NO_FEEDBACK_BACKOFF[$misses - 1]);
    }

    /**
     * Count a page whose request did not give the page (progress report); never fails the warm-up.
     *
     * @param int $status
     * @param string $url
     * @param string|null $by
     * @return void
     */
    private function recordError(int $status, string $url, ?string $by): void
    {
        try {
            $this->warmupState->recordError($status, $url, $by);
        } catch (\Throwable $e) {
            $this->logger->info('Leggerio: cannot record a warm-up error: ' . $e->getMessage());
        }
    }
}
