<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Csp;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\RumScript;
use Magento\Csp\Api\Data\PolicyInterface;
use Magento\Csp\Api\PolicyCollectorInterface;
use Magento\Csp\Model\Policy\FetchPolicy;

/**
 * Content-Security-Policy additions of the connector:
 *
 * - origin delivery: optimized images and fonts that could not be stored locally load from the service host,
 *   so the host is allowed for img-src and font-src;
 * - field data (0.4.0): the RUM script sends its beacon to the service host (connect-src), and under a strict
 *   policy (script-src without 'unsafe-inline', e.g. Hyvä CSP themes, Luma checkout) its inline text is allowed by
 *   its sha256 hash. The text is the same on every page and in every optimized copy (RumScript), so the hash
 *   stays valid in cached pages, unlike a nonce. The hash is added only where inline scripts are not allowed
 *   anyway: a hash next to 'unsafe-inline' would make browsers ignore 'unsafe-inline' and break the shop's
 *   other inline scripts.
 *
 * Runs after Magento's config / whitelist / dynamic collectors (sortOrder 200 in di.xml), so $defaultPolicies
 * already holds the shop's script-src.
 */
class ServiceHostCollector implements PolicyCollectorInterface
{
    public const DIRECTIVES = ['img-src', 'font-src'];
    public const RUM_DIRECTIVE = 'connect-src';

    /**
     * @param Config $config
     * @param RumScript $rumScript
     */
    public function __construct(
        private readonly Config $config,
        private readonly RumScript $rumScript
    ) {
    }

    /**
     * @inheritDoc
     */
    public function collect(array $defaultPolicies = []): array
    {
        $policies = $defaultPolicies;
        try {
            $origin = $this->config->isOriginActive();
            $rum = $this->config->isRumActive();
            $host = $origin || $rum ? $this->serviceHost() : null;
        } catch (\Throwable $e) {
            return $policies;
        }
        if ($host === null) {
            return $policies;
        }
        if ($origin) {
            foreach (self::DIRECTIVES as $directive) {
                $policies[] = new FetchPolicy($directive, false, [$host]);
            }
        }
        if ($rum) {
            $policies[] = new FetchPolicy(self::RUM_DIRECTIVE, false, [$host]);
            if ($this->isInlineScriptBlocked($defaultPolicies)) {
                $policies[] = new FetchPolicy(
                    'script-src',
                    false,
                    [],
                    [],
                    false,
                    false,
                    false,
                    [],
                    [$this->rumScript->hash() => 'sha256']
                );
            }
        }

        return $policies;
    }

    /**
     * Whether the collected script-src blocks inline scripts (unknown counts as allowed).
     *
     * The collected script-src does not allow inline scripts. Unknown (no script-src collected) counts as
     * allowed: nothing is added then, which cannot break anything.
     *
     * @param PolicyInterface[] $policies
     * @return bool
     */
    private function isInlineScriptBlocked(array $policies): bool
    {
        foreach ($policies as $policy) {
            if ($policy instanceof FetchPolicy && $policy->getId() === 'script-src') {
                return !$policy->isInlineAllowed();
            }
        }

        return false;
    }

    /**
     * Host (with a non-default port) of the configured service URL, as a CSP host source.
     *
     * @return string|null
     */
    private function serviceHost(): ?string
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $parts = parse_url($this->config->getServiceUrl());
        if (!is_array($parts) || empty($parts['host']) || !preg_match('/^[A-Za-z0-9.-]+$/', $parts['host'])) {
            return null;
        }

        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }
}
