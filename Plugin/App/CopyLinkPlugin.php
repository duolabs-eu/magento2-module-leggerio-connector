<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\App;

use DuoLabs\LeggerioConnector\Model\CopyLink;
use Magento\Framework\App\Http as HttpApplication;
use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * "Open copy" link of the report and the Leggerio dashboard (0.9.1): "<page URL>?__gl_copy=1".
 *
 * Runs on Magento\Framework\App\Http::launch() (sortOrder -900, inside the verify route plugin), before the page
 * cache, the routing and the session. For a GET or HEAD whose query has the parameter with the value exactly "1" it
 * takes the parameter out of the request (URI, query parameters, REQUEST_URI and QUERY_STRING), so the page cache
 * key and the page ref are those of the page itself, and marks the request (CopyLink); OriginDelivery then serves the
 * copy to this request only, without a cookie, without split test or field data records, and with
 * "Cache-Control: no-store, private". Anything else (another value, the name encoded, a POST) goes on untouched.
 *
 * No redirect and no cookie: the next view of the page, without the parameter, is a normal view again.
 *
 * "?gl-off=1" (0.9.1, stand 20.12): the parameter that asks for the original page (any value, as
 * OriginDelivery::isOff() always read it) is taken out the same way and the request is marked "off" (CopyLink::isOff).
 * The built-in page cache then answers with the page's own stored original under the page's normal key, the same
 * entry and the same response time visitors get with the module off, instead of an entry of its own that a page
 * purge never reaches and that went 16 hours stale on the stand. Behind Varnish the URL keeps the parameter (its own
 * object, purged by the page's tags); Magento renders the original.
 */
class CopyLinkPlugin
{
    public const PARAM = '__gl_copy';
    public const OFF_PARAM = 'gl-off';

    /**
     * @param HttpRequest $request
     * @param CopyLink $copyLink
     */
    public function __construct(
        private readonly HttpRequest $request,
        private readonly CopyLink $copyLink
    ) {
    }

    /**
     * Mark a copy link request and remove the parameter; any request goes on to Magento.
     *
     * @param HttpApplication $subject
     * @param callable $proceed
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundLaunch(HttpApplication $subject, callable $proceed)
    {
        try {
            $uri = (string)$this->request->getRequestUri();
            // Decoded for the check only: an encoded name ("gl%2Doff") is found too; queryWithout() decides.
            if (str_contains(rawurldecode($uri), self::PARAM)) {
                $this->apply($uri, self::PARAM, '1');
            }
            $uri = (string)$this->request->getRequestUri();
            if (str_contains(rawurldecode($uri), self::OFF_PARAM)) {
                $this->apply($uri, self::OFF_PARAM, null);
            }
        } catch (\Throwable) {
            // Never break the request: without the mark it is a normal view.
            unset($uri);
        }

        return $proceed();
    }

    /**
     * Mark the request and remove the parameter when the URI has it (copy link, or the original page).
     *
     * @param string $uri
     * @param string $param
     * @param string|null $value The only value accepted; null: any value
     * @return void
     */
    private function apply(string $uri, string $param, ?string $value): void
    {
        $method = strtoupper((string)$this->request->getMethod());
        $query = self::queryWithout($uri, $param, $value);
        if ($query === null || ($method !== 'GET' && $method !== 'HEAD')) {
            return;
        }
        $path = explode('?', $uri, 2)[0];
        $this->request->getUri()->setQuery($query === '' ? null : $query);
        $this->request->getQuery()->offsetUnset($param);
        $this->request->setRequestUri($query === '' ? $path : $path . '?' . $query);
        // phpcs:disable Magento2.Security.Superglobal -- other code (and page cache identifiers) may read them
        unset($_GET[$param]);
        $_SERVER['REQUEST_URI'] = $query === '' ? $path : $path . '?' . $query;
        $_SERVER['QUERY_STRING'] = $query;
        // phpcs:enable Magento2.Security.Superglobal
        if ($param === self::OFF_PARAM) {
            $this->copyLink->markOff();
        } else {
            $this->copyLink->force();
        }
    }

    /**
     * Query of the URI without the parameter, other parameters in their order; null when the URI does not have it
     * (no parameter, or with $value: another value, the parameter twice with another value).
     *
     * @param string $uri Request URI (path and query)
     * @param string $param
     * @param string|null $value The only value accepted (copy link: "1"); null: any value, also none ("?gl-off")
     * @return string|null
     */
    public static function queryWithout( // phpcs:ignore Magento2.Functions.StaticFunction
        string $uri,
        string $param = self::PARAM,
        ?string $value = '1'
    ): ?string {
        $parts = explode('?', $uri, 2);
        if (!isset($parts[1])) {
            return null;
        }
        $kept = [];
        $found = false;
        foreach (explode('&', $parts[1]) as $pair) {
            if (rawurldecode(explode('=', $pair, 2)[0]) === $param) {
                if ($value !== null && $pair !== $param . '=' . $value) {
                    return null;
                }
                $found = true;
                continue;
            }
            if ($pair !== '') {
                $kept[] = $pair;
            }
        }

        return $found ? implode('&', $kept) : null;
    }
}
