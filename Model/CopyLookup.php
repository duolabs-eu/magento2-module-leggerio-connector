<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Result of looking up the copy of (ref, device) in the request (value object).
 */
class CopyLookup
{
    /** Copy exists and is current: served, X-GL-Cache: HIT. */
    public const FRESH = 'fresh';
    /** Copy marked stale (full flush) or older than the copy lifetime, within the stale limit: served, STALE. */
    public const STALE = 'stale';
    /** Stale for longer than greenlight/origin/stale_max_hours: kept, not served, until the new copy arrives. */
    public const EXPIRED = 'expired';
    /** Other static content version or copy format: not served, deleted after the response. */
    public const INVALID = 'invalid';
    /** No copy. */
    public const NONE = 'none';

    /**
     * @param string $status One of the constants
     * @param CopyRecord|null $copy The copy (FRESH, STALE, EXPIRED)
     * @param array<string,mixed>|false|null $pageRow greenlight_page row when the lookup had to read the table
     *                                                 (null: no row); false: not read
     */
    public function __construct(
        public readonly string $status,
        public readonly ?CopyRecord $copy = null,
        public readonly array|false|null $pageRow = false
    ) {
    }

    /**
     * Whether a copy was found that may be served (fresh or stale).
     *
     * @return bool
     */
    public function isServable(): bool
    {
        return $this->copy !== null && ($this->status === self::FRESH || $this->status === self::STALE);
    }

    /**
     * Whether the copy found is stale.
     *
     * @return bool
     */
    public function isStale(): bool
    {
        return $this->status === self::STALE;
    }
}
