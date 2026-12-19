<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Cache\Type as PagesCache;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Psr\Log\LoggerInterface;

/**
 * Fast read layer in front of greenlight_copy: the "greenlight_pages" cache type.
 *
 * Key gl_<sha1(ref|device)>; value: one JSON line {sourceHash, applied, storedAt, assetVersion, format, staleAt}, a
 * newline, then the raw HTML (not JSON-escaped, which keeps entries small). Tags: the page's own cache tags plus
 * GREENLIGHT_PAGE (added by the cache type). Lifetime: the full page cache TTL.
 *
 * "No copy" is cached too ({"none":true} and no HTML, NEGATIVE_LIFETIME seconds), so pages without a copy do not
 * query the table on every view. Cleaning this cache type drops only this layer; the copies stay in the table.
 */
class PageStore
{
    public const KEY_PREFIX = 'gl_';
    public const DEFAULT_LIFETIME = 86400;
    public const NEGATIVE_LIFETIME = 60;
    private const TAG_PATTERN = '/^[A-Za-z0-9_]+$/';

    /**
     * @param PagesCache $cache
     * @param Json $json
     * @param PageCacheConfig $pageCacheConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PagesCache $cache,
        private readonly Json $json,
        private readonly PageCacheConfig $pageCacheConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Cache key of the fast-layer entry of a page copy.
     *
     * @param string $ref
     * @param string $device
     * @return string
     */
    public function copyKey(string $ref, string $device): string
    {
        return self::KEY_PREFIX . sha1($ref . '|' . $device);
    }

    /**
     * Copy from the fast layer: the copy, false for a cached "no copy", null when not in this layer.
     *
     * @param string $ref
     * @param string $device
     * @return CopyRecord|false|null The copy; false = cached "no copy"; null = not in this layer (ask the table)
     */
    public function load(string $ref, string $device): CopyRecord|false|null
    {
        $raw = $this->cache->load($this->copyKey($ref, $device));
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $pos = strpos($raw, "\n");
        if ($pos === false) {
            return null;
        }
        try {
            $meta = $this->json->unserialize(substr($raw, 0, $pos));
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (!is_array($meta)) {
            return null;
        }
        if (($meta['none'] ?? false) === true) {
            return false;
        }
        $html = substr($raw, $pos + 1);
        // Entries of an older module version carry no delivery settings fingerprint: read the copy from the table
        // instead.
        if (!is_string($meta['sourceHash'] ?? null) || $html === '' || !array_key_exists('configFingerprint', $meta)) {
            return null;
        }
        $fingerprint = $meta['configFingerprint'];
        $applied = is_array($meta['applied'] ?? null)
            ? array_values(array_filter($meta['applied'], 'is_string'))
            : [];
        $version = $meta['assetVersion'] ?? null;

        return new CopyRecord(
            $ref,
            $device,
            $html,
            $meta['sourceHash'],
            $applied,
            is_string($version) && $version !== '' ? $version : null,
            // Entries written by 0.3.0 have no format: never served as a valid copy of the current format.
            (int)($meta['format'] ?? 0),
            (int)($meta['storedAt'] ?? 0),
            isset($meta['staleAt']) && is_int($meta['staleAt']) ? $meta['staleAt'] : null,
            is_string($fingerprint) && $fingerprint !== '' ? $fingerprint : null
        );
    }

    /**
     * Store a copy in the fast layer with its cache tags.
     *
     * @param CopyRecord $copy
     * @param string[] $tags Page cache tags
     * @return bool
     */
    public function saveCopy(CopyRecord $copy, array $tags): bool
    {
        if ($copy->html === '') {
            return false;
        }
        $meta = $this->json->serialize([
            'sourceHash' => $copy->sourceHash,
            'applied' => array_values(array_filter($copy->applied, 'is_string')),
            'storedAt' => $copy->createdAt,
            'assetVersion' => $copy->assetVersion,
            'format' => $copy->format,
            'staleAt' => $copy->staleAt,
            'configFingerprint' => $copy->configFingerprint,
        ]);

        return (bool)$this->cache->save(
            $meta . "\n" . $copy->html,
            $this->copyKey($copy->ref, $copy->device),
            $this->sanitizeTags($tags),
            $this->getLifetime()
        );
    }

    /**
     * Remember for a short time that (ref, device) has no copy.
     *
     * @param string $ref
     * @param string $device
     * @return bool
     */
    public function saveMissing(string $ref, string $device): bool
    {
        return (bool)$this->cache->save(
            $this->json->serialize(['none' => true]) . "\n",
            $this->copyKey($ref, $device),
            [],
            self::NEGATIVE_LIFETIME
        );
    }

    /**
     * Remove the fast-layer entry of a page copy.
     *
     * @param string $ref
     * @param string $device
     * @return void
     */
    public function remove(string $ref, string $device): void
    {
        $this->cache->remove($this->copyKey($ref, $device));
    }

    /**
     * Remove entries carrying any of the tags.
     *
     * @param string[] $tags
     * @return void
     */
    public function cleanByTags(array $tags): void
    {
        $tags = $this->sanitizeTags($tags);
        if ($tags !== []) {
            $this->cache->clean(\Zend_Cache::CLEANING_MODE_MATCHING_ANY_TAG, $tags);
        }
    }

    /**
     * Drop the whole fast layer (entries tagged GREENLIGHT_PAGE); the table is not touched.
     *
     * @return void
     */
    public function cleanAll(): void
    {
        $this->cache->clean();
    }

    /**
     * Same lifetime as pages in the full page cache.
     *
     * @return int
     */
    public function getLifetime(): int
    {
        try {
            $ttl = (int)$this->pageCacheConfig->getTtl();
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: cannot read the page cache TTL: ' . $e->getMessage());
            $ttl = 0;
        }

        return $ttl > 0 ? $ttl : self::DEFAULT_LIFETIME;
    }

    /**
     * Unique tags valid for the cache backend (letters, digits, underscore).
     *
     * @param array<int|string,mixed> $tags
     * @return string[]
     */
    public function sanitizeTags(array $tags): array
    {
        $result = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $tag = trim($tag);
            if ($tag !== '' && preg_match(self::TAG_PATTERN, $tag)) {
                $result[$tag] = true;
            }
        }

        return array_map('strval', array_keys($result));
    }
}
