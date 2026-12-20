<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * "Open copy" of the report and the Leggerio dashboard (0.9.1): this request, and only this one, gets the optimized
 * copy (shared instance: set by Plugin\App\CopyLinkPlugin before the page cache, read by RequestVariant and
 * OriginDelivery).
 *
 * The request is the page's own request without the parameter (same page cache key, same copy); the response:
 * - is the copy whatever the split test group or the off cookies of the browser (RequestVariant);
 * - sets no cookie and records nothing for the split test or field data: the field data script is taken out of the
 *   page, and nothing is submitted to the service;
 * - is "Cache-Control: no-store, private": neither the browser, Varnish (whose key still has the parameter) nor a CDN
 *   keeps it. The built-in page cache stores, as for any request of the page, the original it rendered under the
 *   page's normal key, never the copy.
 */
class CopyLink
{
    private bool $forced = false;
    private bool $off = false;

    /**
     * Mark the current request as "?gl-off=1" (0.9.1, stand 20.12): the parameter was taken out of the request, so
     * the built-in page cache serves the page's own stored original (normal key), not an entry of its own that a
     * page purge never reaches.
     *
     * @return void
     */
    public function markOff(): void
    {
        $this->off = true;
    }

    /**
     * Whether the current request asked for the original page ("?gl-off=1", taken out of the request).
     *
     * @return bool
     */
    public function isOff(): bool
    {
        return $this->off;
    }

    /**
     * Mark the current request as a copy link.
     *
     * @return void
     */
    public function force(): void
    {
        $this->forced = true;
    }

    /**
     * Whether the current request is a copy link.
     *
     * @return bool
     */
    public function isForced(): bool
    {
        return $this->forced;
    }
}
