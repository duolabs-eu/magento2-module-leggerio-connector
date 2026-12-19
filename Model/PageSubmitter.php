<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Psr\Log\LoggerInterface;

/**
 * Decides whether a rendered page must be sent to the service and sends it after the response (PHP shutdown).
 *
 * Decision against the greenlight_page row (see decide()): the same source hash already sent or ready is not sent
 * again, a failure blocks the page for an hour, a submission blocks it for ten minutes. Nothing is sent without an
 * active licence lease.
 *
 * Since 0.3.1 the request also carries "reason" (visitor | warmup | refresh), "pageType", "template" and
 * "assetVersion"; a stale copy that is still served is ordered again once
 * ("refresh"), like a stale page.
 *
 * Delivery settings (Config::getDeliveryFingerprint(): service URL, field data script, local assets) are recorded
 * with every submission. A page last sent under other settings is sent again even when its copy looks current or the
 * HTML (source hash) is unchanged: the copy the service made then may embed the old service host. The source hash
 * itself stays HTML-only, it is a contract with the service.
 *
 * A visitor cannot make the module record and submit arbitrary URLs (NewPageGuard).
 * Marketing parameters are removed from the URL that is recorded and sent; a URL with any other parameter that is
 * not significant is never submitted; new pages are rate-limited per store. The warm-up (signed token, URLs from
 * greenlight_page and the sitemap) passes the same URL check, so old junk rows are dropped (Warmer), but is not
 * rate-limited: sitemap placeholder rows (ref url_<sha1>) are never found under the page cache ref, so every
 * sitemap page is "new" to the decision, and visitors must not be able to stall the warm-up by using up the
 * limit. greenlight:submit (force) is exempt from both.
 *
 * A page is submitted only when the request asks for its canonical URL (CanonicalPath: home page, the
 * exact request path of a URL rewrite, a configured path), so path parameters and spelling variants create no
 * rows; the warm-up passes the same check. The new-page limit has a per-client share (NewPageGuard).
 * A new URL with a query is refused (variant-limit) when its path already has Config::getVariantsPerPath() rows
 * with a query (counted via greenlight_page.path_hash; rows from before 0.4.3 carry none and are not counted, nor
 * are rows not seen within the cleanup age, which the cleanup removes anyway;
 * concurrent first visits can overshoot by the number of parallel requests). A visitor-caused submission sets
 * last_seen_at (PageRepository::saveSubmitted()), which keeps query rows in the warm-up and out of the cleanup.
 *
 * 0.4.10: a submission the service refuses with 422 invalid_url (the URL is not on the site's origin or public host,
 * e.g. a row of the old domain after the site moved) can never succeed: the row is removed with its copies
 * (PageRemover) instead of being marked failed, and one notice per process (after the submissions) gives the count.
 * Any other 4xx / 5xx answer is handled as before.
 */
class PageSubmitter
{
    public const OUTCOME_SCHEDULED = 'scheduled';
    public const OUTCOME_UNCHANGED = 'unchanged';
    public const OUTCOME_IN_FLIGHT = 'in-flight';
    public const OUTCOME_RECENT_FAILURE = 'recent-failure';
    public const OUTCOME_RECENT_SUBMIT = 'recent-submit';
    public const OUTCOME_NOT_CONFIGURED = 'not-configured';
    public const OUTCOME_EMPTY = 'empty';
    public const OUTCOME_TOO_LARGE = 'too-large';
    public const OUTCOME_UNLICENSED = 'unlicensed';
    /** The URL has a query parameter that does not make a distinct page (?x=1): not recorded. */
    public const OUTCOME_QUERY_IGNORED = 'query-ignored';
    /**
     * The request is not for a canonical storefront URL (path parameters, other case or encoding, "//", "?&&"): not
     * recorded (CanonicalPath).
     */
    public const OUTCOME_PATH_IGNORED = 'path-ignored';
    /**
     * The rewrite lookup of the canonical check failed (database error): neither recorded nor dropped; the warm-up
     * keeps the row and tries again.
     */
    public const OUTCOME_PATH_UNKNOWN = 'path-unknown';
    /** The path already has the configured number of query variants: not recorded. */
    public const OUTCOME_VARIANT_LIMIT = 'variant-limit';
    /** Too many new pages in this minute for the store or the client: not recorded. */
    public const OUTCOME_NEW_PAGE_LIMIT = 'new-page-limit';
    /** Page cache hit without cache tags for a page whose tags are not known yet. */
    public const OUTCOME_NO_TAGS = 'no-tags';
    /**
     * Shutdown: the page was invalidated (generation raised) after the decision to send it; its HTML may predate the
     * change, so nothing is recorded or sent. The next render sends fresh HTML.
     */
    public const OUTCOME_OUTDATED_RENDER = 'outdated-render';

    /** Internal decision: send the page. */
    public const DECISION_SUBMIT = 'submit';

    public const MAX_HTML_BYTES = 5242880;
    /** Optional abilities of this module the service may use (0.9.0). */
    public const CAPABILITIES = ['upload_assets'];
    public const FAILURE_BACKOFF = 3600;
    public const SUBMIT_THROTTLE = 60;
    public const TRANSIENT_BACKOFF = 600;
    public const IN_FLIGHT_WINDOW = 900;
    /** Error code of a 422 answer to optimize whose URL the service does not accept for the site. */
    public const ERROR_INVALID_URL = 'invalid_url';

    /**
     * @var array<string, true> Refs already scheduled in this process
     */
    private array $scheduled = [];

    /**
     * Rows removed after 422 invalid_url in this process (logged once, after the submissions).
     *
     * @var int
     */
    private int $invalidUrlRemoved = 0;

    /**
     * @param Config $config
     * @param ApiClientInterface $apiClient
     * @param PageRepository $pageRepository
     * @param ShutdownScheduler $shutdownScheduler
     * @param Clock $clock
     * @param LicenceState $licenceState
     * @param LoggerInterface $logger
     * @param NewPageGuard $newPageGuard
     * @param RenderGeneration $renderGeneration Generation read before the render (request-scoped)
     * @param CanonicalPath $canonicalPath
     * @param PageRemover $pageRemover
     * @param CopyStore $copyStore
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly Config $config,
        private readonly ApiClientInterface $apiClient,
        private readonly PageRepository $pageRepository,
        private readonly ShutdownScheduler $shutdownScheduler,
        private readonly Clock $clock,
        private readonly LicenceState $licenceState,
        private readonly LoggerInterface $logger,
        private readonly NewPageGuard $newPageGuard,
        private readonly RenderGeneration $renderGeneration,
        private readonly CanonicalPath $canonicalPath,
        private readonly PageRemover $pageRemover,
        private readonly CopyStore $copyStore
    ) {
    }

    /**
     * Read the generation of the page row before the render, so the shutdown write can be guarded with it.
     *
     * Start of a request that will render a page (built-in page cache miss): read the generation of its row now,
     * before the render, with one primary-key read; handle() guards the shutdown write with it (RenderGeneration).
     *
     * @param string $ref
     * @return void
     */
    public function readGenerationBeforeRender(string $ref): void
    {
        if ($ref === '' || !$this->config->isConfigured()) {
            return;
        }
        $this->renderGeneration->remember($ref, $this->pageRepository->getGeneration($ref));
    }

    /**
     * Decide in the request, send after the response.
     *
     * @param PageSnapshot $page
     * @param bool $copyMissing No copy is served for the device of the current request
     * @param bool $force Ignore the decision rules (greenlight:submit)
     * @param bool $copyStale The copy served is stale: a new one is wanted
     * @param array<string,mixed>|false|null $row The page row when the caller already read it (null: no row),
     *                                             false: read it here
     * @param bool $warmup The module's own warm-up request (signed token): not counted against the new-page limit
     * @return string One of the OUTCOME_* constants
     */
    public function handle(
        PageSnapshot $page,
        bool $copyMissing,
        bool $force = false,
        bool $copyStale = false,
        array|false|null $row = false,
        bool $warmup = false
    ): string {
        if (!$this->config->isConfigured()) {
            return self::OUTCOME_NOT_CONFIGURED;
        }
        if (!$this->licenceState->isActive()) {
            return self::OUTCOME_UNLICENSED;
        }
        if ($page->html === '') {
            return self::OUTCOME_EMPTY;
        }
        if (strlen($page->html) > self::MAX_HTML_BYTES) {
            return self::OUTCOME_TOO_LARGE;
        }
        if (isset($this->scheduled[$page->ref])) {
            return self::OUTCOME_SCHEDULED;
        }

        if (!$force) {
            // Recorded and sent without marketing parameters; null: a parameter that does not make a page.
            $url = $this->newPageGuard->significantUrl($page->url);
            if ($url === null) {
                // A row of this URL (recorded before the allow-list) is read only for the warm-up, which asks for the
                // rows of the table; a visitor's junk parameter costs no read.
                if ($row === false && ($warmup || $page->reason === PageSnapshot::REASON_WARMUP)) {
                    $row = $this->readRow($page->ref);
                }
                $this->dropIgnoredRow($page, $row, self::OUTCOME_QUERY_IGNORED);

                return self::OUTCOME_QUERY_IGNORED;
            }
            if ($url !== $page->url) {
                $page = $page->withUrl($url);
            }
        }

        // The row as of the decision. The shutdown write (saveSubmitted()) is guarded by the generation read before
        // the render when there is one, else by this row's (guardGeneration()).
        $row = $row === false ? $this->pageRepository->get($page->ref) : $row;
        // The policy of the page changed (or the page was sent by a module that did not send it): a new copy is
        // wanted, like for a stale one; the served copy stays until the new one is stored (submit() drops it when
        // the policy changed).
        $cspChanged = $row !== null && $page->csp !== null && ($row['csp_hash'] ?? null) !== $page->getCspHash();
        $decision = $force
            ? self::DECISION_SUBMIT
            : $this->decide($row, $page->getSourceHash(), $this->clock->now(), $copyMissing, $copyStale || $cspChanged);

        if ($decision !== self::DECISION_SUBMIT) {
            return $decision;
        }
        // After the decision: a known page that is not sent now needs no check (on a page cache hit the check may
        // cost one URL rewrite lookup). Before no-tags and the limit: an ignored URL uses up nothing.
        if (!$force) {
            $canonical = $this->canonicalPath->classify($page->storeId);
            if ($canonical === CanonicalPath::UNKNOWN) {
                return self::OUTCOME_PATH_UNKNOWN;
            }
            if ($canonical !== CanonicalPath::CANONICAL) {
                $this->dropIgnoredRow($page, $row, self::OUTCOME_PATH_IGNORED);

                return self::OUTCOME_PATH_IGNORED;
            }
        }
        // No-tags before the new-page limit: a page that is not sent must not use up the per-minute limit.
        if ($this->lacksTags($page)) {
            return self::OUTCOME_NO_TAGS;
        }
        // A page never seen before (no row under its ref) counts against the per-minute limit, unless the
        // module's warm-up asked for it: its URLs come from the table and the sitemap, whose placeholder rows
        // (ref url_<sha1>) are never found under the page cache ref.
        $warmup = $warmup || $page->reason === PageSnapshot::REASON_WARMUP;
        if (!$force && $row === null && !$warmup) {
            // Before the rate limit: a refused variant uses up nothing.
            if ($this->isVariantLimitReached($page->url)) {
                return self::OUTCOME_VARIANT_LIMIT;
            }
            if (!$this->newPageGuard->allowNewPage($page->storeId)) {
                return self::OUTCOME_NEW_PAGE_LIMIT;
            }
        }

        $this->scheduled[$page->ref] = true;
        $generation = $this->guardGeneration($page->ref, $row);
        $seen = !$force && !$warmup;
        $this->shutdownScheduler->schedule(function () use ($page, $generation, $seen): void {
            $this->submit($page, $generation, $seen);
        });

        return self::OUTCOME_SCHEDULED;
    }

    /**
     * Page row by ref; null when there is none, false when it cannot be read (logged).
     *
     * @param string $ref
     * @return array<string, mixed>|null|false False: the read failed (logged)
     */
    private function readRow(string $ref): array|null|false
    {
        try {
            return $this->pageRepository->get($ref);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read the page entry: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Remove the real row of a URL that was just answered path-ignored or query-ignored.
     *
     * 0.8.1: a request answered path-ignored / query-ignored for a URL that already has a real row (recorded before
     * the rule, or by greenlight:submit, which skips it) removes that row: it can never be submitted again. Before,
     * only the warm-up removed it, and only when it saw the answer (built-in page cache feedback); behind Varnish the
     * row stayed due and was warmed every minute. Only the row of this very URL (same ref and same recorded URL);
     * sitemap placeholders are left to the warm-up. A failed delete is logged; the request is not affected.
     *
     * @param PageSnapshot $page
     * @param array<string,mixed>|null|false $row
     * @param string $outcome
     * @return void
     */
    private function dropIgnoredRow(PageSnapshot $page, array|null|false $row, string $outcome): void
    {
        if (!is_array($row) || (string)($row['ref'] ?? '') !== $page->ref
            || $this->pageRepository->isPlaceholder($page->ref)
            || trim((string)($row['url'] ?? '')) !== trim($page->url)
        ) {
            return;
        }
        try {
            $this->pageRepository->delete($page->ref);
            // Without the query: it may carry personal data (e-mail addresses in campaign links, search terms).
            $this->logger->info(sprintf(
                'Leggerio: %s is not a canonical storefront URL (%s), removed from the page list.',
                LogUrl::strip($page->url),
                $outcome
            ));
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf(
                'Leggerio: cannot remove %s (%s): %s',
                LogUrl::strip($page->url),
                $outcome,
                $e->getMessage()
            ));
        }
    }

    /**
     * Whether the path of a URL with a query already has the maximum number of query variants.
     *
     * A URL with a query whose path already has getVariantsPerPath() rows with a query that the cleanup keeps (rows
     * not seen within the cleanup age do not count, PageRepository::countQueryVariants()). A failed count allows.
     *
     * @param string $url
     * @return bool
     */
    private function isVariantLimitReached(string $url): bool
    {
        $cap = $this->config->getVariantsPerPath();
        if ($cap <= 0 || !str_contains(explode('#', $url, 2)[0], '?')) {
            return false;
        }
        try {
            $variants = $this->pageRepository->countQueryVariants(
                $url,
                $this->clock->now() - $this->config->getCleanupDays() * 86400
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: query variant count failed: ' . $e->getMessage());

            return false;
        }
        if ($variants < $cap) {
            return false;
        }
        $this->logger->debug(sprintf(
            'Leggerio: %s not recorded: its path already has %d entries with a query.',
            LogUrl::strip($url),
            $variants
        ));

        return true;
    }

    /**
     * Generation the shutdown write is guarded by (PageRepository::saveSubmitted()).
     *
     * Read before the render (built-in page cache miss, readGenerationBeforeRender()): an invalidation committed
     * while the page rendered raised it, so this render is outdated. "No row" before the render is inserted only
     * while still absent; a row created meanwhile is an outdated render as well.
     *
     * Fallback, the guard as it was before the pre-render read: the generation of the row read after the render
     * ($row). Used when nothing was read before the render of this ref: a built-in page cache hit (no render, the
     * entry is served as stored), Varnish (the module only sees the finished response), a page cache identifier that
     * changed during the render, or a failed pre-render read. Only invalidations after that read are caught then.
     *
     * @param string $ref
     * @param array<string,mixed>|null $row
     * @return int|null
     */
    private function guardGeneration(string $ref, ?array $row): ?int
    {
        $beforeRender = $this->renderGeneration->get($ref);
        if ($beforeRender !== false) {
            return $beforeRender;
        }

        return $row === null ? null : (int)($row['generation'] ?? 0);
    }

    /**
     * A built-in page cache hit carries no cache tags outside developer mode (the Kernel removes X-Magento-Tags
     * before storing the entry). With no stored tags either (first time seen, sitemap placeholder) the copy could
     * never be invalidated by a product or category change, so the page is not sent now; the next render (cache
     * miss) carries the tags and is sent then.
     *
     * @param PageSnapshot $page
     * @return bool
     */
    private function lacksTags(PageSnapshot $page): bool
    {
        foreach ($page->tags as $tag) {
            if (is_string($tag) && $tag !== '') {
                return false;
            }
        }
        if ($this->pageRepository->getTags($page->ref) !== []) {
            return false;
        }
        $this->logger->debug(sprintf(
            'Leggerio: %s not sent: page cache hit without cache tags and none stored; it is sent on the next'
            . ' render.',
            LogUrl::strip($page->url)
        ));

        return true;
    }

    /**
     * Decide whether to submit the page or why not, from its row and the state of its copy.
     *
     * @param array<string,mixed>|null $row Normalized greenlight_page row
     * @param string $sourceHash
     * @param int $now
     * @param bool $copyMissing
     * @param bool $copyStale The served copy is stale (full cache flush, older than the copy lifetime)
     * @return string DECISION_SUBMIT or an OUTCOME_* reason not to send
     */
    public function decide(
        ?array $row,
        string $sourceHash,
        int $now,
        bool $copyMissing,
        bool $copyStale = false
    ): string {
        if ($row === null || $this->pageRepository->isPlaceholder((string)$row['ref'])) {
            return self::DECISION_SUBMIT;
        }
        $state = (string)$row['state'];
        $failedAt = $row['failed_at'];
        $submittedAt = $row['submitted_at'];
        $sinceSubmit = $submittedAt !== null ? $now - $submittedAt : null;
        // Last sent under other delivery settings (service URL, ...): neither its copy, nor its failure, nor a result
        // still awaited from that submission counts; only the per-page throttle below applies.
        $otherSettings = $this->sentUnderOtherSettings($row);

        if (!$otherSettings && $state === PageRepository::STATE_FAILED
            && $failedAt !== null && $now - $failedAt < self::FAILURE_BACKOFF
        ) {
            return self::OUTCOME_RECENT_FAILURE;
        }
        // The HTML of a page differs on every render (form key, timestamps), so its hash says nothing about
        // whether the content changed. What matters is whether a valid copy exists: Magento removes copies
        // by cache tag when the content changes.
        // A stale page whose copy still exists was marked for re-optimization ("Re-optimize all", full cache
        // flush), or the copy itself is stale: the old copy keeps being served while a new one is ordered below.
        if ($otherSettings) {
            // Not "unchanged", not "in flight": the result of that submission is dropped by ResultsPuller.
            return $sinceSubmit !== null && $sinceSubmit < self::SUBMIT_THROTTLE
                ? self::OUTCOME_RECENT_SUBMIT
                : self::DECISION_SUBMIT;
        }
        if (!$copyMissing && !$copyStale && $state !== PageRepository::STATE_STALE) {
            return self::OUTCOME_UNCHANGED;
        }
        // Already sent and the result has not been collected yet: wait for it.
        if ($state === PageRepository::STATE_SUBMITTED
            && $sinceSubmit !== null
            && $sinceSubmit < self::IN_FLIGHT_WINDOW
        ) {
            return self::OUTCOME_IN_FLIGHT;
        }
        // The last attempt hit a transient error (service busy or unreachable): back off for longer.
        if ($state === PageRepository::STATE_PENDING
            && $sinceSubmit !== null
            && $sinceSubmit < self::TRANSIENT_BACKOFF
        ) {
            return self::OUTCOME_RECENT_SUBMIT;
        }
        // No copy and nothing in flight (first time, copy invalidated or expired): send, but not more often
        // than once a minute per page.
        if ($sinceSubmit !== null && $sinceSubmit < self::SUBMIT_THROTTLE) {
            return self::OUTCOME_RECENT_SUBMIT;
        }

        return self::DECISION_SUBMIT;
    }

    /**
     * Check whether the row was last sent under other delivery settings than the current ones.
     *
     * Rows without a recorded fingerprint (sent by an older module version) count as current.
     *
     * @param array<string,mixed> $row Normalized greenlight_page row
     * @return bool
     */
    private function sentUnderOtherSettings(array $row): bool
    {
        $recorded = $row['config_fingerprint'] ?? null;
        if (!is_string($recorded) || $recorded === '') {
            return false;
        }
        $current = $this->config->getDeliveryFingerprint();

        return $current !== '' && $recorded !== $current;
    }

    /**
     * Normalized hash of the page as sent (0.9.0, parked results): the HTML without per-render values
     * (HtmlNormalizer) together with its Content-Security-Policy, so a result made under another policy is never
     * used for the page (see dropCopiesOfOtherPolicy()). Null when it cannot be computed.
     *
     * @param PageSnapshot $page
     * @return string|null
     */
    private function normHash(PageSnapshot $page): ?string
    {
        $html = HtmlNormalizer::hash($page->html);

        return $html === null ? null : hash('sha256', $html . "\n" . ($page->getCspHash() ?? 'csp-unknown'));
    }

    /**
     * Record the submission and call POST /__gl/api/optimize. Never throws.
     *
     * The row is recorded only while it still has the generation read for the decision (see
     * PageRepository::saveSubmitted()): an invalidation between the decision and this call (PHP shutdown) wins, the
     * page stays "stale" and nothing is sent (OUTCOME_OUTDATED_RENDER).
     *
     * @param PageSnapshot $page
     * @param int|false|null $generation Generation of the row at the decision; null: no row; false: unguarded
     * @param bool $seen Caused by a visitor request (sets last_seen_at)
     * @return ApiResult
     */
    public function submit(PageSnapshot $page, int|false|null $generation = false, bool $seen = false): ApiResult
    {
        $hash = $page->getSourceHash();
        try {
            $pageType = $page->pageType;
            $template = $page->template;
            // The row is read for what the last render recorded (a page cache hit has no layout) and for the policy
            // the page was last sent under.
            $known = $pageType === null || $template === null || $page->csp !== null
                ? $this->pageRepository->get($page->ref)
                : null;
            if ($pageType === null || $template === null) {
                // Page cache hit: no layout in this request; use what the last render recorded.
                $pageType ??= $known['page_type'] ?? null;
                $template ??= $known['template'] ?? null;
            }
            $fingerprint = $this->config->getDeliveryFingerprint();
            $saved = $this->pageRepository->saveSubmitted(
                $page->ref,
                $page->url,
                $page->storeId,
                $hash,
                $page->tags,
                $page->warmable,
                $this->clock->now(),
                $pageType,
                $template,
                $page->assetVersion,
                // A campaign URL's page (own ref) must not take over the clean URL's sitemap placeholder.
                $page->isOwnUrl(),
                $generation,
                $seen,
                $fingerprint !== '' ? $fingerprint : null,
                $page->getCspHash(),
                $this->normHash($page)
            );
            if (!$saved) {
                $this->logger->debug(sprintf(
                    'Leggerio: %s not sent: the page was invalidated after this render was decided; the next render'
                    . ' sends fresh HTML.',
                    LogUrl::strip($page->url)
                ));

                return ApiResult::failure(self::OUTCOME_OUTDATED_RENDER);
            }
            $this->dropCopiesOfOtherPolicy($page, $known);

            $payload = ['ref' => $page->ref, 'url' => $page->url, 'html' => $page->html, 'tags' => $page->tags];
            if ($page->devices !== null) {
                $payload['devices'] = $page->devices;
            }
            if ($page->csp !== null) {
                // Always present once the policy is known: [] = no policy (early first frame allowed), absent =
                // unknown.
                $payload['csp'] = array_values($page->csp);
            }
            $payload += $this->priorityFields($page->reason, $pageType, $template, $page->assetVersion);
            // 0.9.0: the render may ask for missing pub/static files with the upload_assets command (StaticUploader).
            $payload['capabilities'] = self::CAPABILITIES;
            // 0.9.0: whether the service may store and serve subsets of the shop's own fonts (default no); the
            // field wins over the site's setting in the service, for this page.
            $payload['fontSubset'] = $this->config->isFontSubsetAllowed();
            $result = $this->apiClient->optimize($payload);

            if ($result->isSuccess()) {
                $returned = $result->getData()['sourceHash'] ?? null;
                if (is_string($returned) && $returned !== $hash) {
                    $this->logger->error(sprintf(
                        'Leggerio: the service computed sourceHash %s for %s, the module %s; results would never'
                        . ' match, the page is marked failed.',
                        $returned,
                        LogUrl::strip($page->url),
                        $hash
                    ));
                    $this->pageRepository->markFailed($page->ref, $this->clock->now(), $hash);
                }

                return $result;
            }

            $status = $result->getHttpStatus();
            if ($status === 402) {
                // licence_inactive: the lease in the body (already stored by the API client) switches the module
                // off; the page itself is fine and is sent again once the licence is active.
                $this->logger->warning('Leggerio: the service refused optimize: the licence is not active.');
                $this->pageRepository->markPending($page->ref, $hash);
            } elseif ($status === null || $status === 429 || $status >= 500) {
                // Transient: retried by the warm-up / next render once the 10-minute throttle has passed.
                $this->pageRepository->markPending($page->ref, $hash);
            } elseif ($status === 422 && ($result->getData()['error'] ?? null) === self::ERROR_INVALID_URL) {
                $this->removeInvalidUrl($page->ref);
            } else {
                if ($status === 409) {
                    $this->logger->warning(
                        'Leggerio: the service refused optimize (delivery_mode): the site is not set up for the'
                        . ' module in the Leggerio panel.'
                    );
                } else {
                    // 0.9.0: these pages used to turn "failed" without a trace (e.g. 400 invalid_csp, 413).
                    $error = $result->getData()['error'] ?? null;
                    $this->logger->warning(sprintf(
                        'Leggerio: the service refused %s: HTTP %d %s; the page is marked failed.',
                        LogUrl::strip($page->url),
                        $status,
                        is_string($error) ? $error : (string)$result->getError()
                    ));
                }
                $this->pageRepository->markFailed($page->ref, $this->clock->now(), $hash);
            }

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: page submission failed: ' . $e->getMessage(), ['exception' => $e]);

            return ApiResult::failure($e->getMessage());
        }
    }

    /**
     * Remove a row the service refused with 422 invalid_url (with its copies); the count is logged once.
     *
     * 422 invalid_url: the row can never be accepted, it is removed (with its copies) instead of marked failed. The
     * count is logged once per process, after the submissions of this process (the first removal schedules the line).
     *
     * @param string $ref
     * @return void
     */
    private function removeInvalidUrl(string $ref): void
    {
        $this->pageRemover->remove($ref);
        if ($this->invalidUrlRemoved++ === 0) {
            $this->shutdownScheduler->schedule(function (): void {
                $this->logger->notice(sprintf(
                    'Leggerio: removed %d page entr%s the service refused as not on the site\'s host'
                    . ' (422 invalid_url).',
                    $this->invalidUrlRemoved,
                    $this->invalidUrlRemoved === 1 ? 'y' : 'ies'
                ));
            });
        }
    }

    /**
     * Delete the copies made under another Content-Security-Policy than the page has now.
     *
     * The page was last sent under another Content-Security-Policy: the copies made under it are not served any
     * more (for the service the page under another policy is a new version). A page sent without a policy before
     * (older module, or the policy was not known) keeps its copy until the new one is stored.
     *
     * @param PageSnapshot $page
     * @param array<string,mixed>|null $known The row before this submission
     * @return void
     */
    private function dropCopiesOfOtherPolicy(PageSnapshot $page, ?array $known): void
    {
        $recorded = $known['csp_hash'] ?? null;
        if ($page->csp === null || !is_string($recorded) || $recorded === '' || $recorded === $page->getCspHash()) {
            return;
        }
        try {
            $this->copyStore->deleteByRefs([$page->ref]);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'Leggerio: cannot drop the copies of ' . LogUrl::strip($page->url) . ': ' . $e->getMessage()
            );
        }
    }

    /**
     * Optional fields of POST /__gl/api/optimize (reason, page type, template, asset version).
     *
     * Optional fields of POST /__gl/api/optimize since 0.3.1 (queue priority, template reuse); invalid or unknown
     * values are left out, an older service ignores them.
     *
     * @param string $reason
     * @param string|null $pageType
     * @param string|null $template
     * @param string|null $assetVersion
     * @return array<string, string>
     */
    public function priorityFields(string $reason, ?string $pageType, ?string $template, ?string $assetVersion): array
    {
        $fields = [];
        $reasons = [PageSnapshot::REASON_VISITOR, PageSnapshot::REASON_WARMUP, PageSnapshot::REASON_REFRESH];
        $fields['reason'] = in_array($reason, $reasons, true) ? $reason : PageSnapshot::REASON_VISITOR;
        $fields['pageType'] = in_array($pageType, PageRepository::PAGE_TYPES, true)
            ? (string)$pageType
            : PageClassifier::TYPE_OTHER;
        foreach (['template' => $template, 'assetVersion' => $assetVersion] as $name => $value) {
            $value = StaticVersion::sanitize($value);
            if ($value !== null) {
                $fields[$name] = $value;
            }
        }

        return $fields;
    }
}
