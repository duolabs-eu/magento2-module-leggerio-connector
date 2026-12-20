<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Speed-test services that always get the optimized copy (0.9.1).
 *
 * A merchant who sees an optimized page in the admin checks it at once in PageSpeed Insights, GTmetrix or
 * WebPageTest. Those requests are never held out of the copy: RequestVariant returns the copy for them before it
 * looks at off cookies or the split-test group, and the VCL snippet sets X-GL-Variant "o" for them as its last
 * variant rule. Behind Varnish they therefore share the "o" object every other visitor of the copy group gets, so an
 * original can never be stored under a speed-test user agent.
 *
 * The list is deliberately narrow and documented (README, docs): a user agent containing one of these words,
 * case-insensitive.
 * - "Chrome-Lighthouse": PageSpeed Insights and Lighthouse;
 * - "GTmetrix": GTmetrix;
 * - "PTST/": WebPageTest (its agent version follows the slash).
 *
 * The user agent is set by the client, so anyone can ask for the copy this way. That gives nothing a visitor of the
 * copy group does not already get; it only keeps such requests out of the holdout. Field data beacons of these
 * clients are dropped by the service (the beacon carries the same user agent).
 */
class SpeedTestAgent
{
    public const WORDS = ['Chrome-Lighthouse', 'GTmetrix', 'PTST/'];

    /**
     * Whether a user agent belongs to a speed-test service.
     *
     * @param string|null $userAgent
     * @return bool
     */
    public static function matches(?string $userAgent): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        if ($userAgent === null || $userAgent === '') {
            return false;
        }
        foreach (self::WORDS as $word) {
            if (stripos($userAgent, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Varnish regular expression of the list (without the (?i) flag).
     *
     * @return string
     */
    public static function vclPattern(): string // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return implode('|', self::WORDS);
    }
}
