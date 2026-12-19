<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Verify;

/**
 * Answer of SiteVerifier::verify(): signed (JSON body, 200), rate limit exceeded (429 with Retry-After) or invalid
 * (the uniform 404).
 */
class VerifyResult
{
    public const SIGNED = 'signed';
    public const LIMITED = 'limited';
    public const INVALID = 'invalid';

    /**
     * @param string $status One of the constants
     * @param string|null $body JSON body when SIGNED, else null
     * @param int $retryAfter Seconds until the rate-limit window ends when LIMITED (1..RateLimiter::WINDOW), else 0
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $body,
        public readonly int $retryAfter
    ) {
    }

    /**
     * Result: the signed answer body.
     *
     * @param string $body
     * @return self
     */
    public static function signed( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        string $body
    ): self {
        return new self(self::SIGNED, $body, 0);
    }

    /**
     * Result: rate limit reached, retry after the given seconds.
     *
     * @param int $retryAfter
     * @return self
     */
    public static function limited( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        int $retryAfter
    ): self {
        return new self(self::LIMITED, null, max(1, min(RateLimiter::WINDOW, $retryAfter)));
    }

    /**
     * Result: invalid request (404).
     *
     * @return self
     */
    public static function invalid(): self // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
    {
        return new self(self::INVALID, null, 0);
    }
}
