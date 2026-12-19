<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Local copies of optimized images, fonts and reduced stylesheets: pub/media/greenlight/<2 hex>/<32 hex>.<ext>.
 *
 * The name is the first 32 hex characters of sha256(download URL); the URL never influences the path otherwise.
 * Only WebP / AVIF images and WOFF2 / WOFF / OpenType / TrueType fonts are stored, recognized by their first bytes,
 * and (since 0.4.0) reduced stylesheets that pass isSafeCss().
 * Files are written to a temporary name in the same folder and renamed, so a visitor never gets half a file.
 */
class AssetStorage
{
    public const DIR = 'greenlight';
    public const EXT_WEBP = 'webp';
    public const EXT_AVIF = 'avif';
    public const EXT_CSS = 'css';
    public const EXTENSIONS = ['webp', 'avif', 'woff2', 'woff', 'ttf', 'otf', 'css'];
    public const TMP_SUFFIX = '.tmp';
    /** Leftover temporary files (a crashed write) older than this are removed by the cleanup. */
    public const TMP_MAX_AGE = 3600;

    private const NAME_PATTERN = '/^[0-9a-f]{32}\.(webp|avif|woff2|woff|ttf|otf|css)$/';
    /** AVIF: ISO-BMFF "ftyp" box whose major or a compatible brand is avif / avis. */
    private const AVIF_BRANDS = ['avif', 'avis'];

    /** @var WriteInterface|null */
    private ?WriteInterface $directory = null;

    /**
     * @var array<string, string> Media base URL per store ID
     */
    private array $mediaUrls = [];

    /**
     * @param Filesystem $filesystem
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Path inside pub/media for a download URL and an extension.
     *
     * @param string $url
     * @param string $ext
     * @return string
     */
    public function pathFor(string $url, string $ext): string
    {
        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new \InvalidArgumentException('Unsupported asset type: ' . $ext);
        }
        $hash = substr(hash('sha256', $url), 0, 32);

        return self::DIR . '/' . substr($hash, 0, 2) . '/' . $hash . '.' . $ext;
    }

    /**
     * An already stored file for the URL (any allowed extension when $ext is null), touched so the cleanup keeps it.
     *
     * @param string $url
     * @param string|null $ext
     * @return string|null Media path
     */
    public function reuse(string $url, ?string $ext): ?string
    {
        $directory = $this->directory();
        foreach ($ext !== null ? [$ext] : self::EXTENSIONS as $candidate) {
            $path = $this->pathFor($url, $candidate);
            if ($directory->isFile($path)) {
                $directory->touch($path);

                return $path;
            }
        }

        return null;
    }

    /**
     * File type by content: webp, woff2, woff, otf, ttf, or null for anything else.
     *
     * @param string $content
     * @return string|null
     */
    public static function detectType( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $content
    ): ?string {
        if (strlen($content) < 12) {
            return null;
        }
        $head = substr($content, 0, 4);
        $type = match (true) {
            $head === 'RIFF' && substr($content, 8, 4) === 'WEBP' => 'webp',
            self::isAvif($content) => 'avif',
            $head === 'wOF2' => 'woff2',
            $head === 'wOFF' => 'woff',
            $head === 'OTTO' => 'otf',
            $head === "\x00\x01\x00\x00" => 'ttf',
            default => null,
        };
        // Defense in depth: nothing that could be executed or rendered as a page, whatever its first bytes.
        if ($type !== null && (stripos($content, '<?php') !== false || stripos($content, '<?=') !== false)) {
            return null;
        }

        return $type;
    }

    /**
     * Whether the content is an AVIF image (ftyp box with an avif brand).
     *
     * @param string $content
     * @return bool
     */
    private static function isAvif( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $content
    ): bool {
        if (substr($content, 4, 4) !== 'ftyp') {
            return false;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- reads the 4-byte length header of the stored value
        $size = unpack('N', substr($content, 0, 4))[1] ?? 0;
        if ($size < 16 || $size > 256 || $size > strlen($content)) {
            return false;
        }
        // Major brand at 8, minor version at 12, compatible brands from 16 to the end of the box.
        $brands = [substr($content, 8, 4)];
        for ($offset = 16; $offset + 4 <= $size; $offset += 4) {
            $brands[] = substr($content, $offset, 4);
        }

        return array_intersect($brands, self::AVIF_BRANDS) !== [];
    }

    /**
     * A reduced stylesheet that may be served from the shop's media URL: UTF-8 text, nothing that looks like markup
     * or code, no @import, and every url() absolute (https://, //) or data:. A relative url() would resolve against
     * the media URL (possibly a CDN host) instead of the service, so such a sheet stays on the service.
     *
     * @param string $content
     * @return bool
     */
    public static function isSafeCss( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $content
    ): bool {
        if ($content === '' || !mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")
            || preg_match('/<\?|<\s*\/?\s*(script|html|body|iframe|svg)\b|@import/i', $content)
        ) {
            return false;
        }
        if (preg_match_all('/url\(\s*(["\']?)\s*([^"\')\s]*)/i', $content, $matches) === false) {
            return false;
        }
        foreach ($matches[2] as $url) {
            if (!preg_match('#^(https?:)?//|^data:#i', $url)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate and write atomically.
     *
     * @param string $url Download URL (determines the name)
     * @param string $ext Expected extension
     * @param string $content
     * @return string Media path
     * @throws \RuntimeException When the content is not the expected type or cannot be written
     */
    public function store(string $url, string $ext, string $content): string
    {
        $type = $ext === self::EXT_CSS
            ? (self::isSafeCss($content) ? self::EXT_CSS : null)
            : self::detectType($content);
        if ($type === null || $type !== $ext) {
            throw new \RuntimeException(sprintf('content is not %s (detected: %s)', $ext, $type ?? 'unknown'));
        }
        $path = $this->pathFor($url, $ext);
        $directory = $this->directory();
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . self::TMP_SUFFIX;
        try {
            $directory->writeFile($tmp, $content);
            $directory->renameFile($tmp, $path);
        } catch (\Throwable $e) {
            try {
                if ($directory->isExist($tmp)) {
                    $directory->delete($tmp);
                }
            } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- cleanup removes it
                // Removed by the cleanup later.
            }
            throw new \RuntimeException('cannot write ' . $path . ': ' . $e->getMessage(), 0, $e);
        }

        return $path;
    }

    /**
     * Public URL of a stored file for a store view.
     *
     * Public URL of a stored file for a store view: its secure media base URL + path. Works with a media base URL
     * on another domain or a CDN.
     *
     * @param string $path
     * @param int|null $storeId
     * @return string
     * @throws \RuntimeException When the store view has no usable media base URL
     */
    public function publicUrl(string $path, ?int $storeId): string
    {
        $key = (string)($storeId ?? 'default');
        if (!isset($this->mediaUrls[$key])) {
            $store = $this->storeManager->getStore($storeId);
            if (!$store instanceof Store) {
                throw new \RuntimeException('unexpected store object');
            }
            $base = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA, true);
            if (!preg_match('#^(https?:)?//[^/\s]+/#i', $base) && !str_starts_with($base, '/')) {
                throw new \RuntimeException('media base URL is not absolute: ' . $base);
            }
            $this->mediaUrls[$key] = rtrim($base, '/') . '/';
        }

        return $this->mediaUrls[$key] . $path;
    }

    /**
     * Delete files last written or reused before $olderThan (all files when null).
     *
     * @param int|null $olderThan Unix time
     * @param int $now
     * @return array{deleted: int, deletedBytes: int, files: int, bytes: int}
     */
    public function clean(?int $olderThan, int $now): array
    {
        $report = ['deleted' => 0, 'deletedBytes' => 0, 'files' => 0, 'bytes' => 0];
        $directory = $this->directory();
        if (!$directory->isDirectory(self::DIR)) {
            return $report;
        }
        foreach ($directory->read(self::DIR) as $folder) {
            if (!preg_match('#^' . self::DIR . '/[0-9a-f]{2}$#', $folder) || !$directory->isDirectory($folder)) {
                continue;
            }
            foreach ($directory->read($folder) as $file) {
                // phpcs:ignore Magento2.Functions.DiscouragedFunction -- name of an entry listed by the Filesystem directory read
                $name = basename($file);
                $isTmp = str_ends_with($name, self::TMP_SUFFIX);
                if (!$isTmp && !preg_match(self::NAME_PATTERN, $name)) {
                    continue;
                }
                try {
                    $stat = $directory->stat($file);
                } catch (\Throwable) {
                    continue;
                }
                $mtime = (int)($stat['mtime'] ?? 0);
                $size = (int)($stat['size'] ?? 0);
                $expired = $isTmp
                    ? $mtime < $now - self::TMP_MAX_AGE || $olderThan === null
                    : $olderThan === null || $mtime < $olderThan;
                if ($expired) {
                    $directory->delete($file);
                    if (!$isTmp) {
                        $report['deleted']++;
                        $report['deletedBytes'] += $size;
                    }
                } elseif (!$isTmp) {
                    $report['files']++;
                    $report['bytes'] += $size;
                }
            }
        }

        return $report;
    }

    /**
     * Writable media directory.
     *
     * @return WriteInterface
     */
    private function directory(): WriteInterface
    {
        return $this->directory ??= $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
    }
}
