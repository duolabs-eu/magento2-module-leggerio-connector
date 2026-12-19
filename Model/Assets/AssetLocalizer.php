<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\LogUrl;
use Psr\Log\LoggerInterface;

/**
 * Replaces references to optimized images and fonts on the service (https://<service>/__gl/img?…, /__gl/font/…)
 * in an optimized page by local copies in pub/media/greenlight.
 *
 * Looked at: src, href, srcset, imagesrcset attributes and url(…) in style attributes and <style> elements. Scripts
 * and comments are left alone. The HTML is processed as text (no DOM round trip): only the URLs change, every
 * other byte stays as the service sent it. Attribute values are entity-decoded for the request (&amp; → &) and
 * the replacement is written HTML-escaped.
 *
 * Images are requested as WebP (f=webp) and stored as .webp; fonts keep the extension of their path (or the one
 * of the response Content-Type). A resource that cannot be fetched or stored keeps its service URL (and is tried
 * again the next time a page with it is stored). Limits per page: 150 resources, 40 MB downloaded, 25 seconds.
 *
 * Since 0.4.0:
 * - AVIF (site flag avif): in <source type="image/avif"> an explicit f=avif link keeps f=avif, is requested with
 *   Accept: image/avif, checked for the ftyp/avif signature and stored as .avif. When one of its links cannot be
 *   stored locally the whole <source> is dropped, so the browser takes the WebP <img> of the <picture>.
 * - Reduced stylesheets (site flag unusedCss): /__gl/css/… in data-gl-href is stored as .css when the sheet passes
 *   AssetStorage::isSafeCss() (absolute url() only); otherwise it stays on the service. /__gl/css/… in any other
 *   attribute (href, …) stays on the service as before.
 *
 * @SuppressWarnings(PHPMD.CyclomaticComplexity)
 */
class AssetLocalizer
{
    public const MAX_FILES = 150;
    public const MAX_PAGE_BYTES = 41943040;
    public const TIME_BUDGET = 25.0;

    private const KIND_IMG = 'img';
    private const KIND_FONT = 'font';
    private const KIND_CSS = 'css';

    private const CONTENT_TYPES = [
        'image/webp' => 'webp',
        'image/avif' => 'avif',
        'text/css' => 'css',
        'font/woff2' => 'woff2',
        'application/font-woff2' => 'woff2',
        'font/woff' => 'woff',
        'application/font-woff' => 'woff',
        'application/x-font-woff' => 'woff',
        'font/ttf' => 'ttf',
        'application/x-font-ttf' => 'ttf',
        'font/otf' => 'otf',
        'application/x-font-otf' => 'otf',
        'application/vnd.ms-opentype' => 'otf',
    ];

    /**
     * Comments, scripts (both skipped), <style> elements and start tags. Possessive quantifiers keep the
     * backtracking linear on large documents.
     */
    private const HTML_PATTERN = '~<!--(?:[^-]++|-(?!->))*+-->'
        . '|<script\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>(?:[^<]++|<(?!/script))*+</script\s*>'
        . '|(<style\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>)((?:[^<]++|<(?!/style))*+)(</style\s*>)'
        . '|<[a-zA-Z][^\s/>"\']*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>~i';

    /**
     * Unquoted values end at whitespace or ">" like in browsers ("=" is common in unquoted query strings).
     */
    private const ATTRIBUTE_PATTERN = '~(\s)([^\s"\'>/=]++)(\s*=\s*)("[^"]*+"|\'[^\']*+\'|[^\s"\'>][^\s>]*+)~';

    private const CSS_QUOTE = '&quot;|&#0*34;|&#x0*22;|&#0*39;|&#x0*27;|&apos;|["\']';

    /**
     * @var array<string, string> Download URL => media path, for this process
     */
    private array $resolved = [];

    /**
     * @var array<string, true> Download URLs that failed in this process (not retried for the next page)
     */
    private array $failedInRun = [];

    /**
     * Per-page state.
     *
     * @var array{
     *     prefix: string, scheme: string, storeId: int|null, mediaBase: string, start: float, bytes: int,
     *     urls: array<string, string|null>, avifSource: bool, avifMissed: bool, cssAttribute: bool,
     *     stats: array{files: int, downloaded: int, bytes: int, reused: int, failed: int, skipped: int}
     * }|null
     */
    private ?array $page = null;

    /**
     * @param AssetStorage $storage
     * @param AssetDownloader $downloader
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AssetStorage $storage,
        private readonly AssetDownloader $downloader,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Replace service asset URLs (/__gl/) in the HTML by local copies in the media folder.
     *
     * @param string $html Optimized page from the service
     * @param string $serviceUrl Configured Service URL (https://host[:port])
     * @param int|null $storeId Store view of the page (its media base URL is used)
     * @return array{
     *     html: string,
     *     stats: array{files: int, downloaded: int, bytes: int, reused: int, failed: int, skipped: int},
     *     error: string|null
     * }
     */
    public function localize(string $html, string $serviceUrl, ?int $storeId): array
    {
        $stats = ['files' => 0, 'downloaded' => 0, 'bytes' => 0, 'reused' => 0, 'failed' => 0, 'skipped' => 0];
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($serviceUrl);
        if (!is_array($parts) || empty($parts['host']) || !preg_match('/^[A-Za-z0-9.-]+$/', $parts['host'])
            || stripos($html, '/__gl/') === false
        ) {
            return ['html' => $html, 'stats' => $stats, 'error' => null];
        }
        $authority = $parts['host'] . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
        try {
            $mediaBase = $this->storage->publicUrl('', $storeId);
        } catch (\Throwable $e) {
            return ['html' => $html, 'stats' => $stats, 'error' => 'media URL: ' . $e->getMessage()];
        }

        $this->page = [
            'prefix' => '(?:https?:)?//' . preg_quote($authority, '~') . '/__gl/(?:img(?=[?/#])|font/|css/)',
            'scheme' => strtolower((string)($parts['scheme'] ?? 'https')),
            'storeId' => $storeId,
            'mediaBase' => $mediaBase,
            'start' => $this->clock->monotonic(),
            'bytes' => 0,
            'urls' => [],
            'avifSource' => false,
            'avifMissed' => false,
            'cssAttribute' => false,
            'stats' => $stats,
        ];
        try {
            $result = preg_replace_callback(self::HTML_PATTERN, fn (array $m) => $this->rewriteMarkup($m), $html);
            $stats = $this->page['stats'];
            if (!is_string($result)) {
                return ['html' => $html, 'stats' => $stats, 'error' => 'cannot parse the page (PCRE error '
                    . preg_last_error() . ')'];
            }

            return ['html' => $result, 'stats' => $stats, 'error' => null];
        } finally {
            $this->page = null;
        }
    }

    /**
     * Rewrite service asset URLs in one matched tag or style block.
     *
     * @param array<int|string,string> $match
     * @return string
     */
    private function rewriteMarkup(array $match): string
    {
        $markup = $match[0];
        if (isset($match[3]) && $match[3] !== '') {
            // <style> … </style>: raw text, no entities.
            return $match[1] . $this->rewriteCss($match[2], false) . $match[3];
        }
        if (str_starts_with($markup, '<!--') || strncasecmp($markup, '<script', 7) === 0) {
            return $markup;
        }
        if (stripos($markup, '/__gl/') === false) {
            return $markup;
        }

        // <source type="image/avif"> of a <picture>, and the LCP preload <link type="image/avif"> that goes with it.
        $avifSource = preg_match('~^<(?:source|link)\b~i', $markup) === 1
            && preg_match('~\stype\s*=\s*(["\']?)image/avif\1[\s/>]~i', $markup) === 1;
        $this->page['avifSource'] = $avifSource;
        $this->page['avifMissed'] = false;
        try {
            $result = (string)preg_replace_callback(
                self::ATTRIBUTE_PATTERN,
                fn (array $m) => $m[1] . $m[2] . $m[3] . $this->rewriteAttribute(strtolower($m[2]), $m[4]),
                $markup
            );
        } finally {
            $this->page['avifSource'] = false;
        }
        // An AVIF source with a link that could not be stored: without it the <picture> falls back to its <img>.
        return $avifSource && $this->page['avifMissed'] ? '' : $result;
    }

    /**
     * Rewrite service asset URLs in one attribute value (src, href, srcset, style, ...).
     *
     * @param string $name Lower-case attribute name
     * @param string $value Raw value including quotes
     * @return string
     */
    private function rewriteAttribute(string $name, string $value): string
    {
        if (!in_array($name, ['src', 'href', 'srcset', 'imagesrcset', 'style', 'data-gl-href'], true)) {
            return $value;
        }
        $quote = $value[0] === '"' || $value[0] === "'" ? $value[0] : '';
        $inner = $quote === '' ? $value : substr($value, 1, -1);
        if (stripos($inner, '/__gl/') === false) {
            return $value;
        }
        $this->page['cssAttribute'] = $name === 'data-gl-href';
        try {
            $inner = match ($name) {
                'srcset', 'imagesrcset' => $this->rewriteSrcset($inner),
                'style' => $this->rewriteCss($inner, true),
                default => $this->rewriteSingle($inner),
            };
        } finally {
            $this->page['cssAttribute'] = false;
        }

        return $quote . $inner . $quote;
    }

    /**
     * Whole value is one URL (surrounding whitespace kept).
     *
     * @param string $raw
     * @return string
     */
    private function rewriteSingle(string $raw): string
    {
        if (!preg_match('/^(\s*)(\S+)(\s*)$/', $raw, $m)) {
            return $raw;
        }

        return $m[1] . $this->replaceUrl($m[2], true) . $m[3];
    }

    /**
     * Rewrite a srcset / imagesrcset value ("URL [descriptor]" candidates); separators and descriptors are kept.
     *
     * @param string $raw
     * @return string
     */
    private function rewriteSrcset(string $raw): string
    {
        $out = '';
        $length = strlen($raw);
        $i = 0;
        while ($i < $length) {
            $j = $i;
            while ($j < $length && (ctype_space($raw[$j]) || $raw[$j] === ',')) {
                $j++;
            }
            $out .= substr($raw, $i, $j - $i);
            $i = $j;
            if ($i >= $length) {
                break;
            }
            while ($j < $length && !ctype_space($raw[$j])) {
                $j++;
            }
            $url = substr($raw, $i, $j - $i);
            $trailing = '';
            while ($url !== '' && str_ends_with($url, ',')) {
                $url = substr($url, 0, -1);
                $trailing .= ',';
            }
            $out .= ($url === '' ? '' : $this->replaceUrl($url, true)) . $trailing;
            $i = $j;
            if ($trailing !== '') {
                continue;
            }
            // Descriptors up to the next comma outside parentheses.
            $depth = 0;
            while ($j < $length) {
                $char = $raw[$j];
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    $depth = max(0, $depth - 1);
                } elseif ($char === ',' && $depth === 0) {
                    break;
                }
                $j++;
            }
            $out .= substr($raw, $i, $j - $i);
            $i = $j;
        }

        return $out;
    }

    /**
     * Rewrite url(…) references in CSS text.
     *
     * @param string $css
     * @param bool $encoded Inside an attribute (entity-encoded)
     * @return string
     */
    private function rewriteCss(string $css, bool $encoded): string
    {
        if (stripos($css, '/__gl/') === false) {
            return $css;
        }
        $pattern = '~(url\(\s*(?:' . self::CSS_QUOTE . ')?\s*)(' . $this->page['prefix'] . '[^\s"\'()\\\\]*?)'
            . '(?=' . self::CSS_QUOTE . '|[)\s\\\\])~i';
        $result = preg_replace_callback(
            $pattern,
            fn (array $m) => $m[1] . $this->replaceUrl($m[2], $encoded),
            $css
        );

        return is_string($result) ? $result : $css;
    }

    /**
     * Replace one service asset URL by its local URL (unchanged when it cannot be localized).
     *
     * @param string $raw URL as written in the document
     * @param bool $encoded Entity-encoded (attribute value)
     * @return string Replacement in the same encoding (the original when it stays on the service)
     */
    private function replaceUrl(string $raw, bool $encoded): string
    {
        if (!preg_match('~^' . $this->page['prefix'] . '~i', $raw)) {
            return $raw;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- HTML5 entities of an attribute value; the Escaper has no decode
        $url = $encoded ? html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $raw;
        $local = $this->localUrl($url);
        if ($local === null) {
            if ($this->page['avifSource']) {
                $this->page['avifMissed'] = true;
            }

            return $raw;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- ENT_HTML5 re-encoding of the same attribute; Escaper differs (no double encoding)
        return $encoded ? htmlspecialchars($local, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $local;
    }

    /**
     * Local URL of a service asset (reused or downloaded once per page); null keeps the service URL.
     *
     * @param string $url Decoded service URL
     * @return string|null Local public URL, null to keep the service URL
     */
    private function localUrl(string $url): ?string
    {
        if (preg_match('/[\s"\'<>\\\\\x00-\x1F\x7F]/', $url)) {
            return null;
        }
        if (str_starts_with($url, '//')) {
            $url = $this->page['scheme'] . ':' . $url;
        }
        $url = explode('#', $url, 2)[0];
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- splits the string only, no request
        $path = (string)parse_url($url, PHP_URL_PATH);
        if (stripos($path, '/__gl/css/') === 0) {
            $kind = self::KIND_CSS;
        } elseif (stripos($path, '/__gl/font/') === 0) {
            $kind = self::KIND_FONT;
        } else {
            $kind = self::KIND_IMG;
        }
        $ext = null;
        $accept = AssetDownloader::ACCEPT_DEFAULT;
        if ($kind === self::KIND_CSS) {
            // A stylesheet is stored only as the reduced copy of data-gl-href; everything else stays on the service.
            if (!$this->page['cssAttribute']) {
                return null;
            }
            $ext = AssetStorage::EXT_CSS;
            $accept = AssetDownloader::ACCEPT_CSS;
        } elseif ($kind === self::KIND_IMG) {
            if ($this->page['avifSource'] && $this->format($url) === AssetStorage::EXT_AVIF) {
                $ext = AssetStorage::EXT_AVIF;
                $accept = AssetDownloader::ACCEPT_AVIF;
            } else {
                $url = $this->withWebp($url);
                $ext = AssetStorage::EXT_WEBP;
            }
        } elseif (preg_match('/\.(woff2|woff|ttf|otf)$/i', $path, $m)) {
            $ext = strtolower($m[1]);
        }

        $key = ($ext ?? '') . '|' . $url;
        if (array_key_exists($key, $this->page['urls'])) {
            return $this->page['urls'][$key];
        }
        $local = $this->resolve($url, $ext, $accept);
        $this->page['urls'][$key] = $local;

        return $local;
    }

    /**
     * First occurrence of a resource on this page: reuse, download or give up.
     *
     * @param string $url Download URL
     * @param string|null $ext Expected extension, null = from the response
     * @param string $accept Accept header of the download
     * @return string|null
     */
    private function resolve(string $url, ?string $ext, string $accept = AssetDownloader::ACCEPT_DEFAULT): ?string
    {
        $stats = &$this->page['stats'];
        if ($stats['files'] >= self::MAX_FILES) {
            $stats['skipped']++;

            return null;
        }
        if (isset($this->resolved[$url])) {
            $stats['files']++;
            $stats['reused']++;

            return $this->page['mediaBase'] . $this->resolved[$url];
        }
        if (isset($this->failedInRun[$url])) {
            $stats['failed']++;

            return null;
        }
        try {
            $path = $this->storage->reuse($url, $ext);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot check a local asset: ' . $e->getMessage());
            $stats['failed']++;

            return null;
        }
        if ($path !== null) {
            $this->resolved[$url] = $path;
            $stats['files']++;
            $stats['reused']++;

            return $this->page['mediaBase'] . $path;
        }

        $remaining = self::TIME_BUDGET - ($this->clock->monotonic() - $this->page['start']);
        $remainingBytes = self::MAX_PAGE_BYTES - $this->page['bytes'];
        if ($remaining < 1 || $remainingBytes <= 0) {
            $stats['skipped']++;

            return null;
        }
        $response = $this->downloader->download(
            $url,
            (int)min(AssetDownloader::TIMEOUT, ceil($remaining)),
            (int)min(AssetDownloader::MAX_BYTES, $remainingBytes),
            $accept
        );
        $error = $response['error'];
        if ($response['ok']) {
            $ext ??= self::CONTENT_TYPES[$response['contentType']] ?? null;
            if ($ext === null) {
                $error = 'unsupported Content-Type "' . $response['contentType'] . '"';
            } else {
                try {
                    $path = $this->storage->store($url, $ext, $response['body']);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
        if ($path === null) {
            $this->failedInRun[$url] = true;
            $stats['failed']++;
            $this->logger->info(sprintf(
                'Leggerio: asset %s stays on the service: %s',
                LogUrl::strip($url),
                $error ?? 'error'
            ));

            return null;
        }
        $size = strlen($response['body']);
        $this->page['bytes'] += $size;
        $this->resolved[$url] = $path;
        $stats['files']++;
        $stats['downloaded']++;
        $stats['bytes'] += $size;

        return $this->page['mediaBase'] . $path;
    }

    /**
     * Value of the f parameter of a service image URL (lower case), null without one.
     *
     * @param string $url
     * @return string|null
     */
    private function format(string $url): ?string
    {
        foreach (explode('&', explode('?', $url, 2)[1] ?? '') as $param) {
            $pair = explode('=', $param, 2);
            if ($pair[0] === 'f') {
                return strtolower($pair[1] ?? '');
            }
        }

        return null;
    }

    /**
     * Set f=webp in the query (replacing any other f), keeping every other parameter byte for byte.
     *
     * @param string $url Without fragment
     * @return string
     */
    private function withWebp(string $url): string
    {
        $parts = explode('?', $url, 2);
        $params = [];
        foreach (explode('&', $parts[1] ?? '') as $param) {
            if ($param !== '' && explode('=', $param, 2)[0] !== 'f') {
                $params[] = $param;
            }
        }
        $params[] = 'f=webp';

        return $parts[0] . '?' . implode('&', $params);
    }
}
