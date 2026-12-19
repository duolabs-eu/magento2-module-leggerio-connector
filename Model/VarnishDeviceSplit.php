<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Remembers what the VCL snippet sends, as last seen by a storefront request behind Varnish:
 * X-GL-Device (device split, snippet of 0.2+) and X-GL-Variant (split test and off cookies, snippet of 0.4.0).
 *
 * Kept in the application cache and written only when a value changes.
 */
class VarnishDeviceSplit
{
    private const CACHE_KEY = 'greenlight_varnish_device_split';
    private const VARIANT_CACHE_KEY = 'greenlight_varnish_variant_split';
    private const LIFETIME = 604800;

    /** @var array<string, string> cache key => last known value */
    private array $current = [];

    /**
     * @param CacheInterface $cache
     */
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * Remember whether requests carry X-GL-Device (device split).
     *
     * @param bool $split
     * @return void
     */
    public function remember(bool $split): void
    {
        $this->store(self::CACHE_KEY, $split);
    }

    /**
     * Whether requests carry X-GL-Device; null when not seen yet.
     *
     * @return bool|null Null when no storefront response has been handled yet
     */
    public function get(): ?bool
    {
        return $this->read(self::CACHE_KEY);
    }

    /**
     * Remember whether requests carry X-GL-Variant.
     *
     * @param bool $present X-GL-Variant was in the request
     * @return void
     */
    public function rememberVariant(bool $present): void
    {
        $this->store(self::VARIANT_CACHE_KEY, $present);
    }

    /**
     * Whether requests carry X-GL-Variant; null when not seen yet.
     *
     * @return bool|null Null when no storefront response has been handled yet
     */
    public function getVariant(): ?bool
    {
        return $this->read(self::VARIANT_CACHE_KEY);
    }

    /**
     * Write the flag to the cache only when it changed.
     *
     * @param string $key
     * @param bool $flag
     * @return void
     */
    private function store(string $key, bool $flag): void
    {
        $value = $flag ? '1' : '0';
        if (!isset($this->current[$key])) {
            $stored = $this->cache->load($key);
            $this->current[$key] = is_string($stored) ? $stored : '';
        }
        if ($this->current[$key] !== $value) {
            $this->cache->save($value, $key, [], self::LIFETIME);
            $this->current[$key] = $value;
        }
    }

    /**
     * Flag from the cache; null when not stored.
     *
     * @param string $key
     * @return bool|null
     */
    private function read(string $key): ?bool
    {
        $stored = $this->cache->load($key);
        if ($stored === '1') {
            return true;
        }

        return $stored === '0' ? false : null;
    }
}
