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
 * - origin delivery: optimized images, fonts and reduced stylesheets that are not stored locally load from the
 *   service host, so the host is allowed for img-src, font-src and style-src (0.8.10: style-src; the service checks
 *   the page's policy before it optimizes, and leaves a page whose style-src refuses its /__gl/css/ URL as it is,
 *   whether or not the shop would store the sheet locally afterwards). A directive the collected policy does not
 *   have falls back to default-src in the browser: it is added as a copy of default-src plus the host, never as the
 *   host alone (that would block the shop's own files); without either directive nothing is restricted and nothing
 *   is added;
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
    public const DIRECTIVES = ['img-src', 'font-src', 'style-src'];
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
                $policy = $this->hostPolicy($directive, $host, $defaultPolicies);
                if ($policy !== null) {
                    $policies[] = $policy;
                }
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
     * Policy that allows the service host for $directive, merged by Magento with the collected one of the same id.
     *
     * The directive is collected: the host alone (Magento merges it in). Not collected but default-src is: a copy of
     * default-src with the host (what the browser applied before, plus the host). Neither: null (nothing restricts).
     *
     * @param string $directive
     * @param string $host
     * @param PolicyInterface[] $collected
     * @return FetchPolicy|null
     */
    private function hostPolicy(string $directive, string $host, array $collected): ?FetchPolicy
    {
        $fallback = null;
        foreach ($collected as $policy) {
            if (!$policy instanceof FetchPolicy) {
                continue;
            }
            if ($policy->getId() === $directive) {
                return new FetchPolicy($directive, false, [$host]);
            }
            if ($policy->getId() === 'default-src') {
                $fallback = $policy;
            }
        }
        if ($fallback === null) {
            return null;
        }

        return new FetchPolicy(
            $directive,
            false,
            array_merge($fallback->getHostSources(), [$host]),
            $fallback->getSchemeSources(),
            $fallback->isSelfAllowed(),
            $fallback->isInlineAllowed(),
            $fallback->isEvalAllowed(),
            $fallback->getNonceValues(),
            $fallback->getHashes(),
            $fallback->isDynamicAllowed(),
            $fallback->areEventHandlersAllowed()
        );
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
