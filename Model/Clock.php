<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Time source (replaceable in tests).
 */
class Clock
{
    /**
     * Unix time in seconds.
     *
     * @return int
     */
    public function now(): int
    {
        return time();
    }

    /**
     * Monotonic seconds for time budgets.
     *
     * @return float
     */
    public function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
