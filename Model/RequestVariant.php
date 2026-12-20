<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * Which variant of a public page the current request must get: the optimized copy (as usual), the original for
 * a visitor in the split test's holdout group (cookie gl_exp=h), or the original for a request
 * carrying one of the configured "off" cookies.
 *
 * Built-in page cache: the cache entry is always the page as Magento rendered it (Kernel::process() stores it
 * before the module replaces the body, Kernel::load() returns it before the module replaces the body), so the
 * decision is taken per request from the request's own cookies and nothing in the cache depends on it.
 *
 * Varnish: Varnish stores the response the module sent, copy or original. The decision must therefore be
 * exactly what Varnish keys on: the request header X-GL-Variant that the VCL snippet of 0.4.0 sets from the same
 * cookies ("o", "h", "off"), with "Vary: X-GL-Variant" on every page response. The module never reads the cookies
 * behind Varnish: a request without the header (snippet of 0.3 or none) gets the copy as usual, the split test
 * does not run (the RUM script assigns nobody) and off cookies have no effect, because serving an original into
 * an object that every visitor shares would poison the cache.
 */
class RequestVariant
{
    public const HEADER = 'X-GL-Variant';
    public const COPY = 'o';
    public const HOLDOUT = 'h';
    public const EXCLUDED = 'off';
    public const VALUES = [self::COPY, self::HOLDOUT, self::EXCLUDED];

    /**
     * @param Config $config
     * @param HttpRequest $request
     */
    public function __construct(
        private readonly Config $config,
        private readonly HttpRequest $request,
        private readonly ?CopyLink $copyLink = null
    ) {
    }

    /**
     * Built-in page cache: decision from the request cookies.
     *
     * @return string o|h|off
     */
    public function forBuiltin(): string
    {
        // 0.9.1: the "Open copy" link and PageSpeed Insights, GTmetrix, WebPageTest always get the copy.
        if ($this->copyLink?->isForced()) {
            return self::COPY;
        }
        $userAgent = $this->request->getServer('HTTP_USER_AGENT');
        if (SpeedTestAgent::matches(is_string($userAgent) ? $userAgent : null)) {
            return self::COPY;
        }
        foreach ($this->config->getOffCookies() as $name) {
            if ($this->request->getCookie($name) !== null) {
                return self::EXCLUDED;
            }
        }
        if ($this->config->isExperimentEnabled() && $this->request->getCookie(RumScript::COOKIE) === self::HOLDOUT) {
            return self::HOLDOUT;
        }

        return self::COPY;
    }

    /**
     * Varnish: the X-GL-Variant request header set by the VCL snippet, normalized; null without the header.
     *
     * @return string|null o|h|off
     */
    public function varnishHeader(): ?string
    {
        $value = $this->request->getHeader(self::HEADER);
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return in_array($value, self::VALUES, true) ? $value : null;
    }

    /**
     * Variant of a request behind Varnish, from the header.
     *
     * Varnish: decision from the header. A holdout header counts only while the split test is on; with the test
     * off the "h" objects hold copies like the "o" ones.
     *
     * @param string|null $header Result of varnishHeader()
     * @return string o|h|off
     */
    public function forVarnish(?string $header): string
    {
        if ($this->copyLink?->isForced()) {
            return self::COPY;
        }
        if ($header === self::EXCLUDED) {
            return self::EXCLUDED;
        }
        if ($header === self::HOLDOUT && $this->config->isExperimentEnabled()) {
            return self::HOLDOUT;
        }

        return self::COPY;
    }
}
