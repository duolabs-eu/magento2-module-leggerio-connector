<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Clock;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use DuoLabs\LeggerioConnector\Model\StaticVersion;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\FlagManager;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Command "upload_assets" (0.9.0): send the service the files of pub/static its render could not load.
 *
 * Why: a CDN or firewall in front of the shop (Cloudflare, site 11 on 19.12.2026) may refuse the service's render
 * the shop's /static/ files; the render then has no stylesheets and gives no copy ("styles_unavailable"). The module
 * runs inside the shop and only makes outbound requests to the service, which the CDN never sees. After a render the
 * service lists the files it missed (command {id, type: "upload_assets", urls: [...]}, at most MAX_URLS); this class
 * reads each from disk and posts it (ApiClientInterface::uploadAsset()); the outcome goes back with the command's
 * ack: {uploaded, missing, refused, deferred, limit}. The service uses the files for the render only and never
 * serves them publicly (owner's rule, 19.12).
 *
 * Only versioned static files: a URL must start with a static base URL of a store (secure or unsecure, scheme
 * ignored), the rest may start with "versionNNN/" (static signing), and maps to pub/static/<rest>. Refused:
 * - another host or path, a query, "..", a backslash, a NUL, any "%" left after one decoding;
 * - an extension outside EXTENSIONS (no PHP, XML, configuration, logs);
 * - a file whose real path (symlinks resolved) is outside the real path of pub/static (developer mode links into
 *   app/ and vendor/: refused; production mode copies the files);
 * - a file over MAX_FILE_BYTES.
 * A file that does not exist is "missing" (static not deployed for that theme or locale; generating it is 0.9.1).
 *
 * Limits per deployed static version (flag greenlight_static_upload): MAX_VERSION_BYTES and MAX_VERSION_FILES; past
 * them nothing more is sent for that version and the ack says limit: true (greenlight:status: "assets limit").
 * Time: at most TIME_BUDGET seconds per command; the files not sent in time are "deferred" (the service asks again).
 * Nothing is sent while the licence is not active.
 */
class StaticUploader
{
    public const TYPE = 'upload_assets';
    public const FLAG_CODE = 'greenlight_static_upload';
    public const MAX_URLS = 200;
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;
    public const MAX_VERSION_BYTES = 50 * 1024 * 1024;
    public const MAX_VERSION_FILES = 3000;
    public const TIME_BUDGET = 20.0;

    /** Allowed extensions and the Content-Type they are sent with. */
    public const EXTENSIONS = [
        'css' => 'text/css',
        'js' => 'application/javascript',
        'mjs' => 'application/javascript',
        'json' => 'application/json',
        'html' => 'text/html',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
    ];

    /**
     * @param ApiClientInterface $apiClient
     * @param StoreManagerInterface $storeManager
     * @param DirectoryList $directoryList
     * @param StaticVersion $staticVersion
     * @param FlagManager $flagManager
     * @param LicenceState $licenceState
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly StoreManagerInterface $storeManager,
        private readonly DirectoryList $directoryList,
        private readonly StaticVersion $staticVersion,
        private readonly FlagManager $flagManager,
        private readonly LicenceState $licenceState,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run one upload_assets command.
     *
     * @param array<string, mixed> $command
     * @return array{uploaded: string[], missing: string[], refused: list<array{url: string, reason: string}>,
     *     deferred: string[], limit: bool, unlicensed?: bool}
     */
    public function upload(array $command): array
    {
        $urls = [];
        foreach (is_array($command['urls'] ?? null) ? $command['urls'] : [] as $url) {
            if (is_string($url) && $url !== '' && strlen($url) <= 2048) {
                $urls[$url] = true;
            }
        }
        $urls = array_slice(array_keys($urls), 0, self::MAX_URLS);
        $result = ['uploaded' => [], 'missing' => [], 'refused' => [], 'deferred' => [], 'limit' => false];
        if (!$this->licenceState->isActive()) {
            return ['deferred' => $urls, 'unlicensed' => true] + $result;
        }
        $root = $this->staticRoot();
        $prefixes = $this->prefixes();
        $usage = $this->usage();
        $start = $this->clock->monotonic();
        $stop = false;
        try {
            foreach ($urls as $url) {
                if ($stop || $result['limit'] || $this->clock->monotonic() - $start >= self::TIME_BUDGET) {
                    $result['deferred'][] = $url;
                    continue;
                }
                if ($root === null) {
                    // pub/static cannot be read here: the shop's problem, not the file's; asked again later.
                    $result['deferred'][] = $url;
                    continue;
                }
                $file = self::resolve($url, $prefixes, $root);
                if ($file[0] === 'refused') {
                    $result['refused'][] = ['url' => $url, 'reason' => 'not_allowed'];
                    continue;
                }
                if ($file[0] !== 'ok') {
                    $result['missing'][] = $url;
                    continue;
                }
                $body = $this->read((string)$file[1]);
                if ($body === null) {
                    $result['missing'][] = $url;
                    continue;
                }
                if (strlen($body) > self::MAX_FILE_BYTES) {
                    $result['refused'][] = ['url' => $url, 'reason' => 'too_large'];
                    continue;
                }
                if ($usage['bytes'] + strlen($body) > self::MAX_VERSION_BYTES
                    || $usage['files'] + 1 > self::MAX_VERSION_FILES
                ) {
                    $result['limit'] = true;
                    $result['deferred'][] = $url;
                    continue;
                }
                $answer = $this->apiClient->uploadAsset($url, self::contentType((string)$file[1]), $body);
                $status = $answer->getHttpStatus() ?? 0;
                $code = $answer->getData()['error'] ?? null;
                $code = is_string($code) && preg_match('~^[a-z0-9_]{1,40}$~', $code) === 1 ? $code : null;
                if ($answer->isSuccess()) {
                    $result['uploaded'][] = $url;
                    if ($status !== 200) {
                        // 201 stored; 200 means the service already had the file (a repeated command): not counted.
                        $usage['bytes'] += strlen($body);
                        $usage['files']++;
                    }
                } elseif ($status === 413 && $code === 'version_limit') {
                    $result['limit'] = true;
                    $result['deferred'][] = $url;
                } elseif (in_array($status, [400, 409, 413, 415, 422], true)) {
                    $result['refused'][] = ['url' => $url, 'reason' => $code ?? 'http_' . $status];
                } else {
                    // 402 (site not active), 401/403 (key), 408/429 (busy), 5xx, no answer: nothing more is sent
                    // now; the service asks again.
                    $result['deferred'][] = $url;
                    $stop = true;
                    if ($status === 402) {
                        $result['unlicensed'] = true;
                    }
                }
            }
        } finally {
            $this->saveUsage($usage, $result['limit']);
        }
        if ($result['limit']) {
            $this->logger->warning(sprintf(
                'Leggerio: assets limit: %d file(s), %d MB of pub/static already sent for static version %s; the'
                . ' service renders the remaining pages without the other files.',
                $usage['files'],
                intdiv($usage['bytes'], 1024 * 1024),
                (string)$usage['version']
            ));
        }

        return $result;
    }

    /**
     * Contents of a checked file inside pub/static, or null when it cannot be read (removed meanwhile, permissions).
     *
     * @param string $path
     * @return string|null
     */
    private function read(string $path): ?string
    {
        try {
            if (!is_readable($path)) {
                return null;
            }
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- a checked file inside pub/static
            $body = @file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1);

            return is_string($body) ? $body : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Upload counters of the deployed static version, for greenlight:status.
     *
     * @return array{version: string|null, files: int, bytes: int, limit: bool}
     */
    public function usage(): array
    {
        $version = $this->staticVersion->get();
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        if (!is_array($data) || ($data['version'] ?? null) !== $version) {
            return ['version' => $version, 'files' => 0, 'bytes' => 0, 'limit' => false];
        }

        return [
            'version' => $version,
            'files' => max(0, (int)($data['files'] ?? 0)),
            'bytes' => max(0, (int)($data['bytes'] ?? 0)),
            'limit' => (bool)($data['limit'] ?? false),
        ];
    }

    /**
     * Keep the counters of the static version.
     *
     * @param array{version: string|null, files: int, bytes: int, limit: bool} $usage
     * @param bool $limit
     * @return void
     */
    private function saveUsage(array $usage, bool $limit): void
    {
        $usage['limit'] = $usage['limit'] || $limit;
        $this->flagManager->saveFlag(self::FLAG_CODE, $usage);
    }

    /**
     * Map a URL to a file inside pub/static.
     *
     * @param string $url
     * @param string[] $prefixes Scheme-less static base URLs ("//host/static/"), lower-case host
     * @param string $root Real path of pub/static, without a trailing slash
     * @return array{0: string, 1: string|null} ["ok", path] or ["refused"|"missing", null]
     */
    public static function resolve( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $url,
        array $prefixes,
        string $root
    ): array {
        // No control characters anywhere (the URL also goes out as a header), no query or fragment.
        if (preg_match('~[\x00-\x1f\x7f]~', $url) === 1
            || preg_match('~^https?:(//[^/?#]+)(/[^?#]*)$~iD', $url, $m) !== 1
        ) {
            return ['refused', null];
        }
        $schemeless = strtolower($m[1]) . $m[2];
        $rest = null;
        foreach ($prefixes as $prefix) {
            if (str_starts_with($schemeless, $prefix)) {
                $rest = substr($schemeless, strlen($prefix));
                break;
            }
        }
        if ($rest === null) {
            return ['refused', null];
        }
        $rest = rawurldecode($rest);
        $rest = (string)preg_replace('~^version[0-9]+/~', '', $rest);
        if ($rest === '' || str_contains($rest, '%') || str_contains($rest, '\\') || str_contains($rest, "\0")
            || preg_match('~(^|/)\.\.?(/|$)~', $rest) === 1 || str_starts_with($rest, '/')
        ) {
            return ['refused', null];
        }
        $extension = strtolower(pathinfo($rest, PATHINFO_EXTENSION));
        // The storefront render never needs the admin theme or Magento's other cache files (security note S-2); since
        // 0.9.1 the merged JS and CSS of "Merge JavaScript/CSS Files" (_cache/merged/*.js, *.css) are allowed: with
        // merging on, jQuery and the sliders live there (site 11).
        if (!isset(self::EXTENSIONS[$extension]) || self::isClosed($rest)) {
            return ['refused', null];
        }
        $full = $root . '/' . $rest;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- containment check of a static file
        $real = realpath($full);
        if ($real === false) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            return [is_link($full) ? 'refused' : 'missing', null];
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        // The real file must have an allowed extension too: a link x.css -> conf.php inside pub/static is refused
        // (security note S-1).
        if (!str_starts_with($real, $root . '/') || !is_file($real)
            || !isset(self::EXTENSIONS[strtolower(pathinfo($real, PATHINFO_EXTENSION))])
            || self::isClosed(substr($real, strlen($root) + 1))
        ) {
            return ['refused', null];
        }

        return ['ok', $real];
    }

    /**
     * Content-Type for a checked file.
     *
     * @param string $path
     * @return string
     */
    public static function contentType(string $path): string // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return self::EXTENSIONS[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /**
     * Real path of pub/static, or null when it cannot be read.
     *
     * @return string|null
     */
    private function staticRoot(): ?string
    {
        try {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $real = realpath($this->directoryList->getPath(DirectoryList::STATIC_VIEW));

            return $real === false ? null : rtrim($real, '/');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Scheme-less static base URLs of the default scope and every store view, secure and unsecure.
     *
     * @return string[]
     */
    private function prefixes(): array
    {
        $prefixes = [];
        try {
            foreach ($this->storeManager->getStores(true) as $store) {
                foreach ([false, true] as $secure) {
                    $base = (string)$store->getBaseUrl(UrlInterface::URL_TYPE_STATIC, $secure);
                    if (preg_match('~^https?:(//[^/?#]+)(/[^?#]*)?$~i', $base, $m) === 1) {
                        $prefixes[strtolower($m[1]) . rtrim($m[2] ?? '', '/') . '/'] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read the static base URLs: ' . $e->getMessage());
        }
        // Longest first: a store under /de/static/ wins over /static/ of the same host.
        $prefixes = array_keys($prefixes);
        usort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $prefixes;
    }

    /**
     * Whether a path inside pub/static is never sent (S-2): the admin theme and Magento's cache folder, except a merged
     * JS or CSS file directly in _cache/merged (0.9.1).
     *
     * @param string $path relative to pub/static, without the version segment
     * @return bool
     */
    private static function isClosed(string $path): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        if (preg_match('~^adminhtml/~i', $path) === 1) {
            return true;
        }
        if (preg_match('~^_cache/~i', $path) !== 1) {
            return false;
        }

        return preg_match('~^_cache/merged/[^/]+\\.(js|css)$~D', $path) !== 1;
    }
}
