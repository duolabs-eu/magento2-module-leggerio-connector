<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Short-lived random tokens for the module's own requests to its shop (warm-up cron, greenlight:submit).
 *
 * The request carries the token in X-GL-Token; only the hash is kept in the application cache, with the purpose.
 * A request with a valid token gets feedback headers (built-in cache; behind Varnish only when the VCL passed it with
 * the warm key, VarnishWarmKey) and, for "submit", a forced submission.
 * The API key is never sent to the shop.
 */
class AccessToken
{
    public const HEADER = 'X-GL-Token';
    public const PURPOSE_WARM = 'warm';
    public const PURPOSE_SUBMIT = 'submit';
    private const KEY_PREFIX = 'greenlight_token_';
    private const LIFETIME = 900;

    /**
     * @param CacheInterface $cache
     */
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /**
     * Issue a random short-lived token for a purpose and remember it in the cache.
     *
     * @param string $purpose
     * @param int $lifetime
     * @return string
     */
    public function issue(string $purpose, int $lifetime = self::LIFETIME): string
    {
        $token = bin2hex(random_bytes(16));
        $this->cache->save($purpose, self::KEY_PREFIX . sha1($token), [], $lifetime);

        return $token;
    }

    /**
     * Purpose of a token issued by issue(), or null when it is unknown, expired or malformed.
     *
     * @param mixed $token
     * @return string|null Purpose of a valid token
     */
    public function purposeOf(mixed $token): ?string
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $purpose = $this->cache->load(self::KEY_PREFIX . sha1($token));

        return in_array($purpose, [self::PURPOSE_WARM, self::PURPOSE_SUBMIT], true) ? $purpose : null;
    }
}
