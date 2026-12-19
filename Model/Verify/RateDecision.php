<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Verify;

/**
 * Outcome of one RateLimiter::check(): allowed, limit exceeded (per client or in all, with the seconds until the
 * current window ends) or error (the limit could not be checked, e.g. database down).
 */
class RateDecision
{
    public const ALLOWED = 'allowed';
    public const LIMITED = 'limited';
    public const ERROR = 'error';

    /**
     * @param string $status One of the constants
     * @param int $retryAfter Seconds until the current window ends (1..RateLimiter::WINDOW) when LIMITED, else 0
     */
    private function __construct(
        public readonly string $status,
        public readonly int $retryAfter
    ) {
    }

    /**
     * Decision: the request is allowed.
     *
     * @return self
     */
    public static function allowed(): self // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
    {
        return new self(self::ALLOWED, 0);
    }

    /**
     * Decision: the limit is reached, retry after the given seconds.
     *
     * @param int $retryAfter
     * @return self
     */
    public static function limited( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        int $retryAfter
    ): self {
        return new self(self::LIMITED, max(1, min(RateLimiter::WINDOW, $retryAfter)));
    }

    /**
     * Decision: the limit could not be checked.
     *
     * @return self
     */
    public static function error(): self // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
    {
        return new self(self::ERROR, 0);
    }

    /**
     * Whether the request is allowed.
     *
     * @return bool
     */
    public function isAllowed(): bool
    {
        return $this->status === self::ALLOWED;
    }

    /**
     * Whether the limit is reached.
     *
     * @return bool
     */
    public function isLimited(): bool
    {
        return $this->status === self::LIMITED;
    }
}
