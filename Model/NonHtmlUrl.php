<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Links that are not pages: files a sitemap may list next to the pages (a PDF datasheet, an image, an archive).
 * They are not warmed, not sent to the service and not measured (22.12.2026: "datasheets/Glossary of Terms.pdf" was
 * shown in the speed report as a CMS page). Decided by the extension of the URL's last path segment; a page URL
 * without an extension or with .html/.php stays a page. Extensions a route may end in (.js, .css, .json, .xml, .txt)
 * are left to the Content-Type check. The answer's Content-Type decides the rest (Warmer).
 */
class NonHtmlUrl
{
    public const EXTENSIONS = [
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv',
        'zip', 'rar', '7z', 'gz', 'tgz', 'tar', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico',
        'tif', 'tiff', 'heic', 'mp3', 'm4a', 'wav', 'ogg', 'mp4', 'm4v', 'webm', 'mov', 'avi', 'mkv',
        'woff', 'woff2', 'ttf', 'otf', 'eot', 'exe', 'dmg', 'apk', 'epub', 'step', 'stp', 'dwg', 'dxf', 'stl',
    ];

    /**
     * Whether the URL points at a file rather than a page.
     *
     * @param string $url
     * @return bool
     */
    public static function is(string $url): bool // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || str_ends_with($path, '/')) {
            return false;
        }
        $name = rawurldecode(basename($path));
        $dot = strrpos($name, '.');
        if ($dot === false) {
            return false;
        }

        return in_array(strtolower(substr($name, $dot + 1)), self::EXTENSIONS, true);
    }

    /**
     * Whether a Content-Type header names something other than an HTML page; an empty header says nothing.
     *
     * @param string|null $contentType
     * @return bool
     */
    public static function isNonHtmlType(?string $contentType): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $type = strtolower(trim(preg_split('/[;,]/', (string)$contentType)[0]));

        return $type !== '' && $type !== 'text/html' && $type !== 'application/xhtml+xml';
    }
}
