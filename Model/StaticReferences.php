<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Static files a stored copy refers to, and the rewrite of its static URLs to another deployed version.
 *
 * A reference is a path below pub/static, found either behind the signature segment of the copy's version
 * (".../version1700000000/frontend/Vendor/theme/en_US/css/styles.css", also "_requirejs/…" for requirejs-config.js,
 * "_cache/merged/…" for merged CSS/JS, bundles, .min files) or, for shops with signing switched off, behind "/static/"
 * directly followed by an area directory. JSON-escaped slashes ("\/") count as slashes. Query strings and fragments
 * are not part of the path. Every theme/locale referenced adds its js-translation.json as an implicit dependency:
 * the HTML never names it, but scripts of the page read it and older themes print a hash of it into the page.
 * Stylesheets add the files they load themselves (stylesheetReferences(), one level deep). Pages built on RequireJS
 * (Luma) load modules, Knockout templates and their resources at runtime that no list covers (usesRequireJs()).
 *
 * Pure functions, no I/O.
 */
class StaticReferences
{
    public const MAX_PATH_LENGTH = 255;
    private const PATH = '[A-Za-z0-9_][A-Za-z0-9_.@+~\-]*(?:/[A-Za-z0-9_.@+~\-]+)*/?';
    private const AREAS = '(?:frontend|adminhtml|base|_requirejs|_cache)/';
    private const THEME = '#^(?:_requirejs/)?(frontend|adminhtml)/([^/]+)/([^/]+)/([^/]+)/#';
    /** Markers of a page that loads RequireJS modules / Knockout templates at runtime (Luma and its descendants) */
    private const REQUIREJS_MARKERS = [
        'requirejs/require',
        'requirejs-config',
        '_requirejs/',
        'data-mage-init',
        'x-magento-init',
    ];

    /**
     * Static files a page's HTML refers to for a static content version, and the implied ones.
     *
     * @param string $html
     * @param string $version Static version the copy was made for (StaticVersion::sanitize()d)
     * @return array{files: string[], implicit: string[]} Sorted, unique; files: named by the HTML; implicit:
     *     js-translation.json of every referenced theme/locale. Directory references (a RequireJS baseUrl, ending
     *     with "/") are not listed. Paths that are unsafe or too long make the copy unverifiable: they are listed as
     *     they are and can never match a recorded hash.
     */
    public static function extract( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $html,
        string $version
    ): array {
        $text = str_replace('\\/', '/', $html);
        $pattern = '#/(?:version' . preg_quote($version, '#') . '/|static/(?=' . self::AREAS . '))('
            . self::PATH . ')#';
        $files = [];
        $implicit = [];
        if (preg_match_all($pattern, $text, $matches)) {
            foreach ($matches[1] as $path) {
                if (str_ends_with($path, '/')) {
                    continue;
                }
                $files[$path] = true;
                if (preg_match(self::THEME, $path, $theme)) {
                    $implicit[sprintf('%s/%s/%s/%s/js-translation.json', $theme[1], $theme[2], $theme[3], $theme[4])]
                        = true;
                }
            }
        }
        $files = array_map('strval', array_keys($files));
        $implicit = array_map('strval', array_keys(array_diff_key($implicit, array_flip($files))));
        sort($files);
        sort($implicit);

        return ['files' => $files, 'implicit' => $implicit];
    }

    /**
     * Whether the page loads RequireJS (its runtime dependencies are not named in the HTML).
     *
     * The page loads RequireJS: its scripts fetch modules, Knockout templates and what they need at runtime, which
     * the HTML does not name. Such a copy cannot be verified by the files it refers to.
     *
     * @param string $html
     * @return bool
     */
    public static function usesRequireJs( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $html
    ): bool {
        $text = str_replace('\\/', '/', $html);
        foreach (self::REQUIREJS_MARKERS as $marker) {
            if (stripos($text, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the path is a stylesheet (.css).
     *
     * @param string $path Below pub/static
     * @return bool
     */
    public static function isStylesheet( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $path
    ): bool {
        return str_ends_with(strtolower($path), '.css');
    }

    /**
     * Files below pub/static a stylesheet loads itself: @import and url(…) references, relative ones resolved against
     * the stylesheet's directory, absolute ones only behind "/static/" (a "versionNNN/" segment right after it is
     * dropped). data:, fragment-only and other-scheme URLs and absolute URLs outside /static/ (media) are not listed.
     * A relative reference leaving pub/static is listed unresolved ("../…"): it is not isSafe() and never matches a
     * recorded hash.
     *
     * @param string $css Stylesheet content
     * @param string $path The stylesheet's path below pub/static
     * @return string[] Sorted, unique
     */
    public static function stylesheetReferences( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $css,
        string $path
    ): array {
        $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
        $urls = [];
        $patterns = [
            '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)#i',
            '#@import\s*(?:"([^"]*)"|\'([^\']*)\')#i',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $css, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $urls[] = implode('', array_slice($match, 1));
                }
            }
        }
        $found = [];
        foreach ($urls as $url) {
            $resolved = self::resolveStylesheetUrl(trim($url), $path);
            if ($resolved !== null) {
                $found[$resolved] = true;
            }
        }
        $found = array_map('strval', array_keys($found));
        sort($found);

        return $found;
    }

    /**
     * Path below pub/static of a URL in a stylesheet, or null when it is not a static file.
     *
     * @param string $url
     * @param string $base Path of the stylesheet below pub/static
     * @return string|null Path below pub/static; null: not a static file
     */
    private static function resolveStylesheetUrl( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url,
        string $base
    ): ?string {
        $url = (string)preg_replace('/[?#].*$/s', '', $url);
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
            if (!preg_match('#^(?:https?:)?//[^/]*(/.*)$#i', $url, $match)) {
                return null;
            }
            $url = $match[1];
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes a URL path string for comparison, no request
        $url = rawurldecode($url);
        if (str_starts_with($url, '/')) {
            $position = strpos($url, '/static/');
            if ($position === false) {
                return null;
            }
            $path = (string)preg_replace('#^version[^/]+/#', '', substr($url, $position + strlen('/static/')));

            return $path !== '' ? $path : null;
        }
        $segments = explode('/', $base);
        array_pop($segments);
        foreach (explode('/', $url) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    return $url;
                }
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }

        return $segments !== [] ? implode('/', $segments) : null;
    }

    /**
     * A path that may be looked up below pub/static: relative, no "." / ".." segment, at most MAX_PATH_LENGTH.
     *
     * @param string $path
     * @return bool
     */
    public static function isSafe(string $path): bool // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        if ($path === '' || strlen($path) > self::MAX_PATH_LENGTH || $path[0] === '/') {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * Point every static URL of version $from at version $to (plain and JSON-escaped slashes).
     *
     * @param string $html
     * @param string $from
     * @param string $to
     * @return string|null Null when "version$from" still occurs afterwards (a reference in a form this rewrite
     *                     does not know, e.g. URL-encoded): the copy must not be kept
     */
    public static function rewrite( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $html,
        string $from,
        string $to
    ): ?string {
        $rewritten = preg_replace(
            '#(/|\\\\/)version' . preg_quote($from, '#') . '(?=/|\\\\/)#',
            '${1}version' . $to,
            $html
        );
        if (!is_string($rewritten)
            || preg_match('#version' . preg_quote($from, '#') . '(?![A-Za-z0-9_.\-])#', $rewritten) !== 0
        ) {
            return null;
        }

        return $rewritten;
    }
}
