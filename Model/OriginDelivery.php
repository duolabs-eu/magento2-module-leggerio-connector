<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Cache\Type as PagesCache;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\Framework\App\Http\Context as HttpContext;
use Magento\Framework\App\PageCache\NotCacheableInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Origin delivery in the request: serve the optimized copy of a public page, or schedule its submission.
 *
 * Built-in page cache: afterLoad() on a cache hit, afterProcess() after a render was stored.
 * Varnish: onVarnishResponse() before a public response leaves for Varnish.
 *
 * A copy is served while it exists and is valid (CopyStore): fresh → X-GL-Cache: HIT, stale (full cache flush,
 * older than the copy lifetime) → STALE and a new copy is ordered ("reason": "refresh"). Without an active
 * licence lease nothing is replaced or submitted: the response gets X-GL-Cache: UNLICENSED.
 *
 * Since 0.4.0 a request of the split test's holdout group or with an "off" cookie gets the original page and
 * submits nothing (X-GL-Cache: HOLDOUT / EXCLUDED); RequestVariant explains how this stays out of the caches.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class OriginDelivery
{
    public const HEADER_CACHE = 'X-GL-Cache';
    public const HEADER_APPLIED = 'X-GL-Applied';
    public const HEADER_DEVICE = 'X-GL-Device';
    public const HEADER_REF = 'X-GL-Ref';
    public const HEADER_SUBMIT = 'X-GL-Submit';
    public const TAGS_HEADER = 'X-Magento-Tags';
    public const OFF_PARAM = 'gl-off';
    public const MAX_APPLIED_LENGTH = 1000;
    public const PAGE_TAG_PREFIX = 'gl_';
    public const OUTCOME_HIT = 'hit';
    public const OUTCOME_NOT_CACHEABLE = 'not-cacheable';
    public const OUTCOME_UNLICENSED = 'unlicensed';
    public const CACHE_HIT = 'HIT';
    public const CACHE_STALE = 'STALE';
    public const CACHE_MISS = 'MISS';
    public const CACHE_UNLICENSED = 'UNLICENSED';
    public const CACHE_HOLDOUT = 'HOLDOUT';
    public const CACHE_EXCLUDED = 'EXCLUDED';
    private const PUBLIC_PATTERN = '/public.*s-maxage=(\d+)/';

    /**
     * @param HttpRequest $request
     * @param PageRef $identifier
     * @param HttpContext $httpContext
     * @param StoreManagerInterface $storeManager
     * @param DeviceDetector $deviceDetector
     * @param CopyStore $copyStore
     * @param PageSubmitter $pageSubmitter
     * @param AccessToken $accessToken
     * @param VarnishDeviceSplit $varnishDeviceSplit
     * @param CacheState $cacheState
     * @param LicenceState $licenceState
     * @param StaticVersion $staticVersion
     * @param PageClassifier $pageClassifier Proxy (di.xml): the layout is read only on the render path
     * @param LoggerInterface $logger
     * @param RequestVariant $requestVariant
     * @param CspHeaders $cspHeaders
     * @param VarnishWarmKey $warmKey
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly PageRef $identifier,
        private readonly HttpContext $httpContext,
        private readonly StoreManagerInterface $storeManager,
        private readonly DeviceDetector $deviceDetector,
        private readonly CopyStore $copyStore,
        private readonly PageSubmitter $pageSubmitter,
        private readonly AccessToken $accessToken,
        private readonly VarnishDeviceSplit $varnishDeviceSplit,
        private readonly CacheState $cacheState,
        private readonly LicenceState $licenceState,
        private readonly StaticVersion $staticVersion,
        private readonly PageClassifier $pageClassifier,
        private readonly LoggerInterface $logger,
        private readonly RequestVariant $requestVariant,
        private readonly CspHeaders $cspHeaders,
        private readonly VarnishWarmKey $warmKey,
        private readonly ?CopyLink $copyLink = null
    ) {
    }

    /**
     * Page cache tag added to X-Magento-Tags in Varnish mode, used to purge exactly this page.
     *
     * @param string $ref
     * @return string
     */
    public static function pageTag(string $ref): string // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        return self::PAGE_TAG_PREFIX . substr(sha1($ref), 0, 12);
    }

    /**
     * Built-in page cache hit: Kernel::load() returned $response (a new object built from the cache entry).
     *
     * @param HttpResponse $response
     * @return void
     */
    public function afterLoad(HttpResponse $response): void
    {
        try {
            $this->load($response);
        } finally {
            $this->finishCopyLink($response);
        }
    }

    /**
     * Built-in page cache hit (see afterLoad()).
     *
     * @param HttpResponse $response
     * @return void
     */
    private function load(HttpResponse $response): void
    {
        if ((int)$response->getHttpResponseCode() !== 200 || $this->isOff()) {
            return;
        }
        $body = (string)$response->getContent();
        if (!$this->isPageRequest($body)) {
            return;
        }
        $purpose = $this->tokenPurpose();
        if (!$this->isLicensed()) {
            $this->markUnlicensed($response, $purpose);

            return;
        }
        // The cache entry is the original page: a holdout / excluded request simply keeps it.
        if ($this->keepsOriginal($response, $this->requestVariant->forBuiltin())) {
            return;
        }
        // Set first, so the module's presence is visible even if something below fails.
        $response->setHeader(self::HEADER_CACHE, 'MISS', true);
        $ref = (string)$this->identifier->getValue();
        $device = $this->deviceDetector->detect($this->userAgent());

        $outcome = self::OUTCOME_HIT;
        $lookup = $this->lookup($ref, $device);
        $served = $this->applyCopy($response, $lookup, $body);
        if (!$served) {
            $response->setHeader(self::HEADER_CACHE, 'MISS', true);
        }
        // A fresh copy served to a visitor needs nothing else (no query). Missing or stale copies, and the module's
        // own requests (warm-up, greenlight:submit), go through the submission decision.
        if ((!$served || $lookup->isStale() || $purpose !== null) && $this->canStoreCopies() && !$this->isCopyLink()) {
            $outcome = $this->pageSubmitter->handle(
                $this->snapshot(
                    $response,
                    $ref,
                    $body,
                    $this->splitTags($this->headerValue($response, self::TAGS_HEADER)),
                    null,
                    $this->reason($served, $purpose),
                    PageClassifier::pageTypeFromHtml($body),
                    null
                ),
                !$served,
                $purpose === AccessToken::PURPOSE_SUBMIT,
                $served && $lookup->isStale(),
                $lookup->pageRow,
                $purpose === AccessToken::PURPOSE_WARM
            );
        }
        if ($purpose !== null) {
            $this->feedback($response, $ref, $outcome);
        }
    }

    /**
     * Built-in page cache miss: Kernel::load() returned false and Magento is about to render the page. For a request
     * that afterProcess() may submit, the generation of the page row is read now, before the render (one primary-key
     * read, PageSubmitter::readGenerationBeforeRender()), so an invalidation committed during the render is caught
     * at the shutdown write (RenderGeneration). Never runs on a cache hit; Varnish never calls Kernel::load().
     *
     * Whether the response will be publicly cacheable is only known after the render, so a miss of a page that turns
     * out private (cart, account) costs this one read too; everything else that already rules out a submission is
     * checked first, without a query. The module's own requests (warm-up, greenlight:submit) are read like visitors.
     *
     * @return void
     */
    public function beforeRender(): void
    {
        if ((!$this->request->isGet() && !$this->request->isHead())
            || $this->request->isXmlHttpRequest()
            || $this->isOff()
            || !$this->canStoreCopies()
            || !$this->isLicensed()
            || $this->requestVariant->forBuiltin() !== RequestVariant::COPY
        ) {
            return;
        }
        $this->pageSubmitter->readGenerationBeforeRender((string)$this->identifier->getValue());
    }

    /**
     * Built-in page cache, after Kernel::process(): serve the stored copy and submit the page when needed.
     *
     * Built-in page cache: Kernel::process() has run. $cacheControl and $tags are the header values captured
     * before it (the kernel rewrites Cache-Control and removes X-Magento-Tags).
     *
     * @param HttpResponse $response
     * @param string $cacheControl
     * @param string $tags
     * @return void
     */
    public function afterProcess(HttpResponse $response, string $cacheControl, string $tags): void
    {
        try {
            $this->process($response, $cacheControl, $tags);
        } finally {
            $this->finishCopyLink($response);
        }
    }

    /**
     * Built-in page cache after Kernel::process() (see afterProcess()).
     *
     * @param HttpResponse $response
     * @param string $cacheControl
     * @param string $tags
     * @return void
     */
    private function process(HttpResponse $response, string $cacheControl, string $tags): void
    {
        $purpose = $this->tokenPurpose();
        if (!$this->isStoredByPageCache($response, $cacheControl) || !$this->canStoreCopies() || $this->isOff()) {
            if ($purpose !== null) {
                $this->notCacheableFeedback($response);
            }

            return;
        }
        $content = (string)$response->getContent();
        if (!$this->isPageRequest($content)) {
            if ($purpose !== null) {
                $this->notCacheableFeedback($response);
            }

            return;
        }
        if (!$this->isLicensed()) {
            $this->markUnlicensed($response, $purpose);

            return;
        }
        // Kernel::process() has already stored the page as rendered; a holdout / excluded request keeps it too.
        if ($this->keepsOriginal($response, $this->requestVariant->forBuiltin())) {
            return;
        }
        // The page was just rendered and stored (as rendered) by the page cache. If an optimized copy of it
        // exists, this visitor gets the copy too; otherwise the header shows the module handled the response.
        $response->setHeader(self::HEADER_CACHE, 'MISS', true);
        $ref = (string)$this->identifier->getValue();
        $device = $this->deviceDetector->detect($this->userAgent());
        $served = false;
        $lookup = new CopyLookup(CopyLookup::NONE);
        try {
            $lookup = $this->lookup($ref, $device);
            $served = $this->applyCopy($response, $lookup, $content);
        } catch (\Throwable $e) {
            $response->setHeader(self::HEADER_CACHE, 'MISS', true);
        }
        if ($this->isCopyLink()) {
            return;
        }
        $outcome = $this->pageSubmitter->handle(
            $this->snapshot(
                $response,
                $ref,
                $content,
                $this->splitTags($tags),
                null,
                $this->reason($served, $purpose),
                $this->renderedPageType($content),
                $this->renderedTemplate()
            ),
            !$served,
            $purpose === AccessToken::PURPOSE_SUBMIT,
            $served && $lookup->isStale(),
            $lookup->pageRow,
            $purpose === AccessToken::PURPOSE_WARM
        );
        if ($purpose !== null) {
            $this->feedback($response, $ref, $outcome);
        }
    }

    /**
     * Varnish: public response about to be sent (and cached by Varnish).
     *
     * With X-GL-Device in the request (VCL snippet installed) the copy of that device is used and Vary gets
     * X-GL-Device; without it every device gets the mobile copy and only the mobile copy is ordered.
     *
     * Feedback (0.8.2): the module's own request (valid X-GL-Token and the warm key in X-GL-Warm, checked here in
     * constant time, VarnishWarmKey) that came through the 0.8.2 VCL (marker X-GL-Warm-Req) gets X-GL-Ref / X-GL-Submit
     * with the same values as on the built-in path, including "not-cacheable" for a response Varnish would not store,
     * and "Cache-Control: private, no-store" (the VCL passes it; a caching CDN in front must not store it either).
     * Any other request never gets them; with an older snippet (no marker) the answer stays without feedback, as in
     * 0.8.1. Varnish is refilled with the page by a plain request (VarnishPrimer).
     *
     * @param HttpResponse $response
     * @return void
     */
    public function onVarnishResponse(HttpResponse $response): void
    {
        try {
            $this->varnishResponse($response);
        } finally {
            $this->finishCopyLink($response);
        }
    }

    /**
     * Varnish response (see onVarnishResponse()).
     *
     * @param HttpResponse $response
     * @return void
     */
    private function varnishResponse(HttpResponse $response): void
    {
        $purpose = $this->tokenPurpose();
        $feedback = $purpose !== null
            && $this->request->getHeader(VarnishWarmKey::MARKER_HEADER) === '1'
            && $this->warmKey->matches($this->request->getHeader(VarnishWarmKey::HEADER));
        $cacheControl = $this->headerValue($response, 'Cache-Control');
        if (!$this->isStoredByPageCache($response, $cacheControl) || $this->isOff()) {
            if ($feedback) {
                $this->notCacheableFeedback($response);
            }

            return;
        }
        if (!$this->isLicensed()) {
            // Original response, no page tag, no Vary: Varnish keeps exactly what it would keep without the module.
            $body = (string)$response->getContent();
            if ($body !== '' && $this->canStoreCopies() && $this->isPageRequest($body)) {
                $this->markUnlicensed($response, $feedback ? $purpose : null);
            } elseif ($feedback) {
                $this->notCacheableFeedback($response);
            }

            return;
        }
        $ref = (string)$this->identifier->getValue();
        $this->addPageTag($response, self::pageTag($ref));

        $device = $this->deviceDetector->normalize($this->request->getHeader(self::HEADER_DEVICE));
        $split = $device !== null;
        $this->varnishDeviceSplit->remember($split);
        if ($split) {
            $this->addVary($response, self::HEADER_DEVICE);
        } else {
            $device = DeviceDetector::MOBILE;
        }
        // Varnish stores what is sent here, so copy and original must live in separate objects: the VCL snippet
        // sets X-GL-Variant from the cookies, and every page object varies on it. Without the header (old or no
        // snippet) there is only one object per page and device, and it must hold the copy.
        $variantHeader = $this->requestVariant->varnishHeader();
        $this->varnishDeviceSplit->rememberVariant($variantHeader !== null);
        if ($variantHeader !== null) {
            $this->addVary($response, RequestVariant::HEADER);
        }

        $body = (string)$response->getContent();
        if ($body === '' || !$this->canStoreCopies() || !$this->isPageRequest($body)) {
            if ($feedback) {
                $this->notCacheableFeedback($response);
            }

            return;
        }
        if ($this->keepsOriginal($response, $this->requestVariant->forVarnish($variantHeader))) {
            return;
        }
        // Varnish path: the copy's age is also bounded by the Varnish maximum copy age (CopyStore::evaluate()).
        $lookup = $this->lookup($ref, $device, true);
        $served = $this->applyCopy($response, $lookup, $body);
        if (!$served) {
            $response->setHeader(self::HEADER_CACHE, 'MISS', true);
        }
        $outcome = self::OUTCOME_HIT;
        if ((!$served || $lookup->isStale() || $purpose !== null) && !$this->isCopyLink()) {
            // Varnish renders the page in this request: layout handles and the action name are available.
            $outcome = $this->pageSubmitter->handle(
                $this->snapshot(
                    $response,
                    $ref,
                    $body,
                    $this->splitTags($this->headerValue($response, self::TAGS_HEADER)),
                    $split ? null : [DeviceDetector::MOBILE],
                    $this->reason($served, $purpose),
                    $this->renderedPageType($body),
                    $this->renderedTemplate()
                ),
                !$served,
                $purpose === AccessToken::PURPOSE_SUBMIT,
                $served && $lookup->isStale(),
                $lookup->pageRow,
                $purpose === AccessToken::PURPOSE_WARM
            );
        }
        if ($feedback) {
            $this->feedback($response, $ref, $outcome);
        }
    }

    /**
     * Copy of (ref, device); nothing is looked up while the fast layer is off.
     *
     * The copy of (ref, device); nothing is looked up while the fast layer (cache type greenlight_pages) is off,
     * so a request never queries the table on every view.
     *
     * @param string $ref
     * @param string $device
     * @param bool $varnish Varnish path (onVarnishResponse())
     * @return CopyLookup
     */
    private function lookup(string $ref, string $device, bool $varnish = false): CopyLookup
    {
        if (!$this->cacheState->isEnabled(PagesCache::TYPE_IDENTIFIER)) {
            return new CopyLookup(CopyLookup::NONE);
        }

        return $this->copyStore->lookup($ref, $device, $varnish);
    }

    /**
     * Replace the body with the stored copy when one may be served (fresh or stale within the limit).
     *
     * @param HttpResponse $response
     * @param CopyLookup $lookup
     * @param string $body
     * @return bool
     */
    private function applyCopy(HttpResponse $response, CopyLookup $lookup, string $body): bool
    {
        // A copy is valid for as long as it exists and was not invalidated: Magento's tag cleaning deletes it when
        // the content changes, a full flush marks it stale. Comparing it with the current HTML byte for byte does
        // not work: every render differs (form key, timestamps), and on shops where the page cache is cold each
        // request is a fresh render.
        $copy = $lookup->copy;
        if ($body === '' || $copy === null || !$lookup->isServable()) {
            return false;
        }
        $applied = $this->appliedHeader($copy->applied);
        try {
            $response->setContent($copy->html);
            $response->setHeader(self::HEADER_CACHE, $lookup->isStale() ? self::CACHE_STALE : self::CACHE_HIT, true);
            if ($applied !== '') {
                $response->setHeader(self::HEADER_APPLIED, $applied, true);
            }
            if ($response->getHeader('Content-Length')) {
                $response->setHeader('Content-Length', (string)strlen($copy->html), true);
            }
        } catch (\Throwable $e) {
            $response->setContent($body);
            $response->clearHeader(self::HEADER_CACHE);
            $response->clearHeader(self::HEADER_APPLIED);
            throw $e;
        }

        return true;
    }

    /**
     * Reason of a submission: refresh, warmup or visitor.
     *
     * "reason" of a submission: refresh while a copy is still served, warmup for the module's own warm-up
     * request, visitor otherwise (also greenlight:submit without a copy).
     *
     * @param bool $served
     * @param string|null $purpose
     * @return string
     */
    private function reason(bool $served, ?string $purpose): string
    {
        if ($served) {
            return PageSnapshot::REASON_REFRESH;
        }

        return $purpose === AccessToken::PURPOSE_WARM ? PageSnapshot::REASON_WARMUP : PageSnapshot::REASON_VISITOR;
    }

    /**
     * Page type of a page rendered in this request: by the full action name, else by its body class.
     *
     * @param string $html
     * @return string|null
     */
    private function renderedPageType(string $html): ?string
    {
        try {
            $action = (string)$this->request->getFullActionName();
        } catch (\Throwable) {
            $action = '';
        }
        if ($action !== '' && trim($action, '_') !== '') {
            return PageClassifier::pageType($action);
        }

        return PageClassifier::pageTypeFromHtml($html);
    }

    /**
     * Layout template signature of the rendered page, or null.
     *
     * @return string|null
     */
    private function renderedTemplate(): ?string
    {
        try {
            return $this->pageClassifier->currentTemplate();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Active licence lease (one flag read per request, memoized by LicenceState). Any error counts as unlicensed.
     *
     * @return bool
     */
    private function isLicensed(): bool
    {
        try {
            return $this->licenceState->isActive();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read the licence state: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Mark the response as not served for lack of a licence (with feedback for the module's own request).
     *
     * @param HttpResponse $response
     * @param string|null $purpose
     * @return void
     */
    private function markUnlicensed(HttpResponse $response, ?string $purpose): void
    {
        $response->setHeader(self::HEADER_CACHE, self::CACHE_UNLICENSED, true);
        if ($purpose !== null) {
            $this->feedback($response, (string)$this->identifier->getValue(), self::OUTCOME_UNLICENSED);
        }
    }

    /**
     * Whether the request keeps the original page (holdout or excluded); marks the response if so.
     *
     * Holdout or excluded request: the original stays, nothing is looked up or submitted (an original view says
     * nothing about the copy, and a submission would be ordered by every such view of a page that has a copy).
     *
     * @param HttpResponse $response
     * @param string $variant RequestVariant::COPY|HOLDOUT|EXCLUDED
     * @return bool True when the response keeps the original
     */
    private function keepsOriginal(HttpResponse $response, string $variant): bool
    {
        if ($variant === RequestVariant::COPY) {
            return false;
        }
        $response->setHeader(
            self::HEADER_CACHE,
            $variant === RequestVariant::HOLDOUT ? self::CACHE_HOLDOUT : self::CACHE_EXCLUDED,
            true
        );

        return true;
    }

    /**
     * Whether this request is an "Open copy" link (CopyLink).
     *
     * @return bool
     */
    private function isCopyLink(): bool
    {
        return $this->copyLink !== null && $this->copyLink->isForced();
    }

    /**
     * Response of an "Open copy" link (0.9.1): kept by nobody, and without the field data / split test script, so the
     * view sets no cookie and records nothing.
     *
     * @param HttpResponse $response
     * @return void
     */
    private function finishCopyLink(HttpResponse $response): void
    {
        if (!$this->isCopyLink()) {
            return;
        }
        try {
            $response->setHeader('Cache-Control', 'no-store, private', true);
            $response->setHeader('X-Robots-Tag', 'noindex', true);
            $body = (string)$response->getContent();
            $stripped = preg_replace('~<script\b[^>]*\bdata-gl-rum=[^>]*>.*?</script>~is', '', $body);
            if (is_string($stripped) && $stripped !== $body) {
                $response->setContent($stripped);
                if ($response->getHeader('Content-Length')) {
                    $response->setHeader('Content-Length', (string)strlen($stripped), true);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: copy link response: ' . $e->getMessage());
        }
    }

    /**
     * Same decision Kernel::process() takes before saving a page.
     *
     * @param HttpResponse $response
     * @param string $cacheControl
     * @return bool
     */
    private function isStoredByPageCache(HttpResponse $response, string $cacheControl): bool
    {
        return preg_match(self::PUBLIC_PATTERN, $cacheControl) === 1
            && (int)$response->getHttpResponseCode() === 200
            && !$response instanceof NotCacheableInterface
            && ($this->request->isGet() || $this->request->isHead());
    }

    /**
     * Whether copies can be stored: both the fast layer and the full page cache are enabled.
     *
     * @return bool
     */
    private function canStoreCopies(): bool
    {
        return $this->cacheState->isEnabled(PagesCache::TYPE_IDENTIFIER)
            && $this->cacheState->isEnabled(FullPageCache::TYPE_IDENTIFIER);
    }

    /**
     * Build the page snapshot to submit from the response and the request.
     *
     * @param HttpResponse $response The response whose HTML is submitted (its Content-Security-Policy is sent along)
     * @param string $ref
     * @param string $html
     * @param string[] $tags
     * @param string[]|null $devices
     * @param string $reason
     * @param string|null $pageType
     * @param string|null $template
     * @return PageSnapshot
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    private function snapshot(
        HttpResponse $response,
        string $ref,
        string $html,
        array $tags,
        ?array $devices,
        string $reason,
        ?string $pageType,
        ?string $template
    ): PageSnapshot {
        return new PageSnapshot(
            $ref,
            (string)$this->request->getUriString(),
            $html,
            $tags,
            $devices,
            $this->storeId(),
            $this->httpContext->getVaryString() === null,
            $reason,
            $pageType,
            $template,
            $this->staticVersion->get(),
            null,
            $this->cspHeaders->enforced($response)
        );
    }

    /**
     * ID of the current store view, or null when it cannot be read.
     *
     * @return int|null
     */
    private function storeId(): ?int
    {
        try {
            return (int)$this->storeManager->getStore()->getId();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Check whether the response body is a whole HTML document requested as a page.
     *
     * Only whole HTML documents requested as pages are optimized. Cacheable AJAX responses (HTML fragments,
     * JSON) pass through the page cache too; replacing those would break the script that asked for them.
     *
     * @param string $body
     * @return bool
     */
    private function isPageRequest(string $body): bool
    {
        if ($this->request->isXmlHttpRequest()) {
            return false;
        }
        $head = ltrim(substr($body, 0, 2048));

        return (stripos($head, '<!doctype html') === 0 || stripos($head, '<html') !== false)
            && stripos($body, '</body>') !== false;
    }

    /**
     * Whether the request asks for the original page (off parameter).
     *
     * @return bool
     */
    private function isOff(): bool
    {
        // 0.9.1: CopyLinkPlugin takes the parameter out of the request (page cache key); a request it left untouched
        // (e.g. a POST) still has it.
        return $this->copyLink?->isOff() === true || $this->request->getQuery(self::OFF_PARAM) !== null;
    }

    /**
     * Purpose of the module's own request token (X-GL-Token), or null for other requests.
     *
     * @return string|null
     */
    private function tokenPurpose(): ?string
    {
        $token = $this->request->getHeader(AccessToken::HEADER);

        return is_string($token) && $token !== '' ? $this->accessToken->purposeOf($token) : null;
    }

    /**
     * User agent of the request, or null.
     *
     * @return string|null
     */
    private function userAgent(): ?string
    {
        $userAgent = $this->request->getServer('HTTP_USER_AGENT');

        return is_string($userAgent) ? $userAgent : null;
    }

    /**
     * Set the ref and submission outcome feedback headers for the module's own request.
     *
     * @param HttpResponse $response
     * @param string $ref
     * @param string $outcome
     * @return void
     */
    private function feedback(HttpResponse $response, string $ref, string $outcome): void
    {
        $response->setHeader(self::HEADER_REF, $ref, true);
        $response->setHeader(self::HEADER_SUBMIT, $outcome, true);
        $this->privateFeedback($response);
    }

    /**
     * Set the "not cacheable" feedback header for the module's own request.
     *
     * @param HttpResponse $response
     * @return void
     */
    private function notCacheableFeedback(HttpResponse $response): void
    {
        $response->setHeader(self::HEADER_SUBMIT, self::OUTCOME_NOT_CACHEABLE, true);
        $this->privateFeedback($response);
    }

    /**
     * Mark a response with feedback headers as private, so no shared cache stores it.
     *
     * A response with feedback headers is for the module's own request only (0.8.2): no shared cache (CDN, Varnish
     * without the snippet) may store it. With the built-in page cache the entry was stored before (Kernel::process()).
     *
     * @param HttpResponse $response
     * @return void
     */
    private function privateFeedback(HttpResponse $response): void
    {
        $response->setHeader('Cache-Control', 'private, no-store', true);
    }

    /**
     * Value of the applied-optimizations header: printable items, comma-separated, cut to the maximum length.
     *
     * @param string[] $applied
     * @return string
     */
    private function appliedHeader(array $applied): string
    {
        $items = [];
        foreach ($applied as $item) {
            $item = preg_replace('/[^\x21-\x7E]/', '', str_replace(',', '', (string)$item));
            if ($item !== null && $item !== '') {
                $items[] = $item;
            }
        }

        return substr(implode(',', $items), 0, self::MAX_APPLIED_LENGTH);
    }

    /**
     * Add a cache tag to the response's tag header once.
     *
     * @param HttpResponse $response
     * @param string $tag
     * @return void
     */
    private function addPageTag(HttpResponse $response, string $tag): void
    {
        $tags = $this->splitTags($this->headerValue($response, self::TAGS_HEADER));
        if (!in_array($tag, $tags, true)) {
            $tags[] = $tag;
        }
        $response->setHeader(self::TAGS_HEADER, implode(',', $tags), true);
    }

    /**
     * Add a header name to Vary unless it is there already (or Vary is "*").
     *
     * @param HttpResponse $response
     * @param string $name
     * @return void
     */
    private function addVary(HttpResponse $response, string $name): void
    {
        $current = $this->headerValue($response, 'Vary');
        $values = array_values(array_filter(array_map('trim', explode(',', $current)), 'strlen'));
        foreach ($values as $value) {
            if (strcasecmp($value, $name) === 0 || $value === '*') {
                return;
            }
        }
        $values[] = $name;
        $response->setHeader('Vary', implode(', ', $values), true);
    }

    /**
     * Split a comma-separated tag header into distinct, non-empty tags.
     *
     * @param string $value
     * @return string[]
     */
    private function splitTags(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), 'strlen')));
    }

    /**
     * Value of a response header ('' when absent).
     *
     * @param HttpResponse $response
     * @param string $name
     * @return string
     */
    private function headerValue(HttpResponse $response, string $name): string
    {
        $header = $response->getHeader($name);

        return $header ? (string)$header->getFieldValue() : '';
    }
}
