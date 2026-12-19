<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;

/**
 * Content hashes (sha1) of files below pub/static, and the deployed_version.txt there.
 *
 * Hashes are memoized for the lifetime of the object (one cron run); forget() drops them. Write times (inode change
 * times, see InodeChangeTime) and stylesheet contents are read from disk on every call. Paths that are not
 * StaticReferences::isSafe() are never read.
 */
class StaticFileHasher
{
    public const VERSION_FILE = 'deployed_version.txt';

    /** @var string|null */
    private ?string $root = null;

    /** @var array<string, string|null> */
    private array $hashes = [];

    /**
     * @param Filesystem $filesystem
     * @param StaticFileTimes $times
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly StaticFileTimes $times
    ) {
    }

    /**
     * The version file as it is on disk now (not memoized: a deployment may write it while a cron run lasts).
     *
     * @return array{version: string, writtenAt: int}|null writtenAt: its write (inode change) time. Null when
     *     pub/static or the file cannot be read
     */
    public function deployed(): ?array
    {
        $root = $this->root();
        if ($root === null) {
            return null;
        }
        $file = $root . self::VERSION_FILE;
        clearstatcache(true, $file);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        $content = $this->quietly(static fn () => file_get_contents($file));
        $version = StaticVersion::sanitize(is_string($content) ? $content : null);
        $writtenAt = $this->times->changedAt($file);
        if ($version === null || $writtenAt === null) {
            return null;
        }

        return ['version' => $version, 'writtenAt' => $writtenAt];
    }

    /**
     * SHA-1 of a file below pub/static (read once per run), or null.
     *
     * @param string $path Relative to pub/static
     * @return string|null sha1 of the content; null when it is not a readable file
     */
    public function hash(string $path): ?string
    {
        if (!array_key_exists($path, $this->hashes)) {
            $this->hashes[$path] = $this->read($path);
        }

        return $this->hashes[$path];
    }

    /**
     * Whether the path is a directory below pub/static.
     *
     * @param string $path Relative to pub/static
     * @return bool
     */
    public function isDirectory(string $path): bool
    {
        $root = $this->root();

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        return $root !== null && StaticReferences::isSafe($path) && is_dir($root . $path);
    }

    /**
     * Write (inode change) time as it is on disk now (not memoized).
     *
     * @param string $path Relative to pub/static
     * @return int|null Null when it does not exist or is not isSafe()
     */
    public function writtenAt(string $path): ?int
    {
        $root = $this->root();
        if ($root === null || !StaticReferences::isSafe($path)) {
            return null;
        }

        return $this->stat($root . $path);
    }

    /**
     * The latest write to the files or their directories (a file created or removed changes its directory's time).
     *
     * @param string[] $paths Relative to pub/static
     * @return int|null Null when none of them nor their directories exist
     */
    public function latestWrite(array $paths): ?int
    {
        $root = $this->root();
        if ($root === null) {
            return null;
        }
        $latest = null;
        $directories = [];
        foreach ($paths as $path) {
            if (!StaticReferences::isSafe($path)) {
                continue;
            }
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- path string of a pub/static file, no filesystem access
            $directory = dirname($path);
            $directories[$directory === '.' ? '' : $directory . '/'] = true;
            $time = $this->stat($root . $path);
            $latest = $time !== null ? max($latest ?? $time, $time) : $latest;
        }
        foreach (array_keys($directories) as $directory) {
            $time = $this->stat($root . $directory);
            $latest = $time !== null ? max($latest ?? $time, $time) : $latest;
        }

        return $latest;
    }

    /**
     * Content of a file below pub/static, or null when it is not readable or larger than the limit.
     *
     * @param string $path Relative to pub/static
     * @param int $maxBytes
     * @return string|null Null when it is not a readable file or larger than $maxBytes
     */
    public function content(string $path, int $maxBytes): ?string
    {
        $root = $this->root();
        if ($root === null || !StaticReferences::isSafe($path)) {
            return null;
        }
        $file = $root . $path;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        $content = $this->quietly(static fn () => file_get_contents($file, false, null, 0, $maxBytes + 1));

        return is_string($content) && strlen($content) <= $maxBytes ? $content : null;
    }

    /**
     * Forget the hashes read so far.
     *
     * @return void
     */
    public function forget(): void
    {
        $this->hashes = [];
    }

    /**
     * SHA-1 of a file below pub/static, or null when it cannot be read.
     *
     * @param string $path
     * @return string|null
     */
    private function read(string $path): ?string
    {
        $root = $this->root();
        if ($root === null || !StaticReferences::isSafe($path)) {
            return null;
        }
        $file = $root . $path;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $hash = $this->quietly(static fn () => sha1_file($file));

        return is_string($hash) ? $hash : null;
    }

    /**
     * Change time of a file, or null when it does not exist.
     *
     * @param string $file Absolute
     * @return int|null
     */
    private function stat(string $file): ?int
    {
        return $this->times->changedAt($file);
    }

    /**
     * Absolute path of pub/static ending with "/", or null when it cannot be read.
     *
     * @return string|null Absolute path of pub/static with a trailing slash
     */
    private function root(): ?string
    {
        if ($this->root === null) {
            try {
                $path = $this->filesystem->getDirectoryRead(DirectoryList::STATIC_VIEW)->getAbsolutePath();
            } catch (\Throwable) {
                return null;
            }
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- pub/static by absolute path; a Filesystem driver would change the constructor
            if (!is_string($path) || $path === '' || !is_dir($path)) {
                return null;
            }
            $this->root = rtrim($path, '/') . '/';
        }

        return $this->root;
    }

    /**
     * Run a read of a static file without a PHP warning.
     *
     * A static file can be replaced by a deploy between the checks and the read: the read then fails quietly
     * (false) instead of writing a PHP warning.
     *
     * @param callable $read Returns the content or false: callable(): (string|false)
     * @return string|false
     */
    private function quietly(callable $read): string|false
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $read();
        } finally {
            restore_error_handler();
        }
    }
}
