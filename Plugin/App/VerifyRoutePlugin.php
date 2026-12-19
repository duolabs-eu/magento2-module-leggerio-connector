<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\App;

use DuoLabs\LeggerioConnector\Model\ClientAddress;
use DuoLabs\LeggerioConnector\Model\Verify\RateLimiter;
use DuoLabs\LeggerioConnector\Model\Verify\RoutePaths;
use DuoLabs\LeggerioConnector\Model\Verify\SiteVerifier;
use DuoLabs\LeggerioConnector\Model\Verify\VerifyResult;
use Magento\Framework\App\Http as HttpApplication;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;

/**
 * GET /greenlight/verify (trial verification, see SiteVerifier), answered by the outermost plugin on
 * Magento\Framework\App\Http::launch() (sortOrder -1000 in etc/di.xml), before Magento loads the area and builds the
 * front controller.
 *
 * Why so early: building the frontend front controller already starts a session (FrontController -> request
 * validator -> CsrfValidator -> FormKey -> Session\Generic, whose constructor calls session_start(), i.e. PHPSESSID).
 * Returning the response without calling $proceed means none of that runs: no session, no routing or action
 * (customer / store context plugins, form_key, store cookie), no page cache (built-in FPC load/save, Varnish plugin),
 * no "controller_front_send_response_before" observers, so no origin delivery (no copy served, nothing submitted).
 * The response is 200/404 with "Cache-Control: no-store", which neither the built-in FPC nor Varnish stores, and is
 * marked "NotCacheable", so the page cache's response plugin does not send the X-Magento-Vary cookie either.
 *
 * Path: the URL path of the request (REQUEST_URI without the query string, not Magento's path info, which would run
 * the store path processor) must be "<path of a store's base URL>greenlight/verify" (see RoutePaths), e.g.
 * "/greenlight/verify", "/de/greenlight/verify" for a store with base URL "https://shop.tld/de/", or
 * "/<store code>/greenlight/verify" with store codes in URLs. A path not ending in "/greenlight/verify" goes on to
 * Magento after one string comparison, without any configuration or database read; a path ending in it with any
 * other prefix gets the invalid answer.
 *
 * Host: the Host header (lower case, without port and trailing dot, [a-z0-9.-] only) must be the host of a secure or
 * unsecure base URL of the default scope or an active store view (RoutePaths, same cache entry as the paths);
 * any other host gets the invalid answer.
 *
 * Maintenance mode: Magento's Bootstrap answers 503 before Http::launch() runs, so this plugin is not reached.
 *
 * Client: ClientAddress (the same visitor key as the new-page limit): Magento's RemoteAddress; when that address is
 * private or loopback (Varnish / nginx on the shop's own host or network), the first public address from the right
 * of X-Forwarded-For, which the shop's own proxy appended and the client cannot forge; IPv6 per /64, CGNAT
 * (100.64.0.0/10) non-public. Without this, behind a local proxy every request would come from 127.0.0.1 and one
 * outsider sending PER_IP requests a minute would keep the only per-client bucket full, so the panel's verification
 * would fail. ClientAddress needs only RemoteAddress and the request, both usable before the area is loaded. An
 * unknown address counts under one shared "unknown" key.
 *
 * Order: the suffix check (no read at all), then the rate limit (RateLimiter::check, counts every request), and
 * only then the shop's paths and hosts (RoutePaths: config cache, on a miss the system config). A limited request
 * never reads the paths and hosts, so a flood of unauthenticated requests cannot make the shop rebuild them (or
 * re-read the configuration after a failed read) more than the limit lets through; RoutePaths caches a failed read
 * for a short time on top of that.
 *
 * Valid request: 200, application/json, {"v":1,"sig":"..."}. Rate limit exceeded (per client or in all): 429 with
 * "Retry-After: <seconds until the current one-minute window ends, 1..60>" and an empty body, whatever else is wrong
 * with the request (the limit is checked first and counts every request; precedence agreed with security, P-05).
 * Anything else, including a rate limiter error (database down): the same 404 with an empty body. All three are
 * "Cache-Control: no-store", NotCacheable, without Set-Cookie. Every non-429 refusal does the same work as a signed
 * answer (rate limit, path and host check, configuration reads, one HMAC, with the dummy key when not signed).
 */
class VerifyRoutePlugin
{
    public const PATH = '/greenlight/verify';

    /** Rate-limit key when ClientAddress knows no address (all such requests share one bucket). */
    public const UNKNOWN_CLIENT = 'unknown';

    /**
     * @param SiteVerifier $verifier
     * @param RoutePaths $routePaths
     * @param HttpRequest $request
     * @param HttpResponse $response
     * @param ClientAddress $clientAddress
     * @param RateLimiter $rateLimiter
     */
    public function __construct(
        private readonly SiteVerifier $verifier,
        private readonly RoutePaths $routePaths,
        private readonly HttpRequest $request,
        private readonly HttpResponse $response,
        private readonly ClientAddress $clientAddress,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    /**
     * Answer the verify route before Magento routes the request; any other request runs as usual.
     *
     * @param HttpApplication $subject
     * @param callable $proceed
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundLaunch(HttpApplication $subject, callable $proceed)
    {
        try {
            $path = explode('?', (string)$this->request->getRequestUri(), 2)[0];
        } catch (\Throwable) {
            $path = '';
        }
        if (!str_ends_with($path, self::PATH)) {
            return $proceed();
        }
        try {
            $httpHost = (string)$this->request->getServer('HTTP_HOST');
        } catch (\Throwable) {
            $httpHost = '';
        }
        try {
            $clientKey = $this->clientAddress->key() ?? self::UNKNOWN_CLIENT;
        } catch (\Throwable) {
            $clientKey = self::UNKNOWN_CLIENT;
        }
        // The rate limit before anything that reads the shop's paths and hosts (check() never throws: ERROR).
        $rate = $this->rateLimiter->check($clientKey);
        $allowedSite = false;
        if (!$rate->isLimited()) {
            try {
                // Both checks always run (no short circuit): the same work whichever of them fails.
                $allowedPath = $this->routePaths->isAllowed($path);
                $allowedHost = $this->routePaths->isAllowedHost(SiteVerifier::normalizeHost($httpHost));
                $allowedSite = $allowedPath && $allowedHost;
            } catch (\Throwable) {
                $allowedSite = false;
            }
        }
        try {
            // Also for a wrong prefix or host: the same work (configuration reads, dummy HMAC) as any other invalid
            // request; the limit already checked above is passed on, not counted again.
            $result = $this->verifier->verify(
                (string)$this->request->getMethod(),
                (string)$this->request->getServer('QUERY_STRING'),
                $httpHost,
                $clientKey,
                $allowedSite,
                $rate
            );
            if (!$allowedSite && $result->status === VerifyResult::SIGNED) {
                $result = VerifyResult::invalid();
            }
        } catch (\Throwable) {
            $result = $rate->isLimited() ? VerifyResult::limited($rate->retryAfter) : VerifyResult::invalid();
        }

        return $this->build($result);
    }

    /**
     * Build the HTTP response of a verify result (200 signed, 429 limited, else 404).
     *
     * @param VerifyResult $result
     * @return HttpResponse
     */
    private function build(VerifyResult $result): HttpResponse
    {
        $signed = $result->status === VerifyResult::SIGNED && $result->body !== null;
        $limited = $result->status === VerifyResult::LIMITED;
        $response = $this->response;
        $response->clearHeaders();
        $response->setHttpResponseCode($signed ? 200 : ($limited ? 429 : 404));
        $response->setHeader('Content-Type', $signed ? 'application/json' : 'text/plain; charset=UTF-8', true);
        $response->setHeader('Cache-Control', 'no-store', true);
        $response->setHeader('X-Robots-Tag', 'noindex', true);
        if ($limited) {
            $response->setHeader('Retry-After', (string)max(1, $result->retryAfter), true);
        }
        $response->setMetadata('NotCacheable', true);
        $response->setBody($signed ? (string)$result->body : '');

        return $response;
    }
}
