<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Cache\Type as PagesCache;
use DuoLabs\LeggerioConnector\Model\Licence\LeaseVerifier;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\PageCache\Model\Cache\Type as FullPageCache;
use Magento\PageCache\Model\Config as PageCacheConfig;

/**
 * Caching application, device split and setup warnings for greenlight:status, the admin and the progress report.
 */
class Diagnostics
{
    public const APPLICATION_BUILTIN = 'builtin';
    public const APPLICATION_VARNISH = 'varnish';

    /**
     * @param Config $config
     * @param PageCacheConfig $pageCacheConfig
     * @param CacheState $cacheState
     * @param VarnishDeviceSplit $varnishDeviceSplit
     * @param LicenceState $licenceState
     * @param LeaseVerifier $leaseVerifier
     */
    public function __construct(
        private readonly Config $config,
        private readonly PageCacheConfig $pageCacheConfig,
        private readonly CacheState $cacheState,
        private readonly VarnishDeviceSplit $varnishDeviceSplit,
        private readonly LicenceState $licenceState,
        private readonly LeaseVerifier $leaseVerifier
    ) {
    }

    /**
     * Licence state for people (greenlight:status, greenlight:run, admin Setup Check).
     *
     * @return array{active: bool, until: string|null, issuedAt: string|null, reason: string|null}
     */
    public function getLicence(): array
    {
        $lease = $this->licenceState->getLease();
        $active = $this->licenceState->isActive();

        return [
            'active' => $active,
            'until' => $lease?->until,
            'issuedAt' => $lease?->issuedAt,
            'reason' => $active ? null : $this->licenceState->reason(),
        ];
    }

    /**
     * Full page cache application in use: built-in or Varnish.
     *
     * @return string builtin|varnish
     */
    public function getApplication(): string
    {
        return (int)$this->pageCacheConfig->getType() === PageCacheConfig::VARNISH
            ? self::APPLICATION_VARNISH
            : self::APPLICATION_BUILTIN;
    }

    /**
     * Built-in cache: always (the module sees the User-Agent). Varnish: X-GL-Device seen in requests; null = unknown.
     *
     * @return bool|null
     */
    public function getDeviceSplit(): ?bool
    {
        return $this->getApplication() === self::APPLICATION_BUILTIN ? true : $this->varnishDeviceSplit->get();
    }

    /**
     * Whether the holdout group and off cookies can be honoured (null = unknown).
     *
     * The holdout group and off cookies can be honoured: always with the built-in cache, behind Varnish only once
     * requests carry X-GL-Variant (VCL snippet of 0.4.0); null = unknown (Varnish, no page rendered yet).
     *
     * @return bool|null
     */
    public function getVariantSplit(): ?bool
    {
        return $this->getApplication() === self::APPLICATION_BUILTIN ? true : $this->varnishDeviceSplit->getVariant();
    }

    /**
     * Setup problems of origin delivery (empty in proxy mode).
     *
     * @return string[]
     */
    public function getWarnings(): array
    {
        if (!$this->config->isOriginMode()) {
            return [];
        }
        $warnings = [];
        if (!$this->config->isEnabled()) {
            $warnings[] = 'The connector is disabled: no optimized pages are served.';
        } elseif (!$this->config->isConfigured()) {
            $warnings[] = 'Service URL or API key is missing: pages cannot be sent for optimization.';
        }
        if (!$this->cacheState->isEnabled(FullPageCache::TYPE_IDENTIFIER)) {
            $warnings[] = 'The "full_page" cache type is disabled: optimized pages are served only from page'
                . ' cache hits, enable it in Cache Management.';
        }
        if (!$this->cacheState->isEnabled(PagesCache::TYPE_IDENTIFIER)) {
            $warnings[] = 'The "greenlight_pages" cache type (fast read layer of the stored copies) is disabled:'
                . ' no optimized pages are served or ordered, enable it in Cache Management.';
        }
        if (!$this->leaseVerifier->isSodiumAvailable()) {
            $warnings[] = 'The PHP sodium extension is missing: licence leases cannot be verified, so no optimized'
                . ' pages are served. Install / enable ext-sodium (bundled with PHP since 7.2).';
        } elseif ($this->config->isEnabled() && $this->config->isConfigured() && !$this->licenceState->isActive()) {
            $warnings[] = 'The licence is not active: original pages are served (X-GL-Cache: UNLICENSED). '
                . $this->licenceState->reason();
        }
        if ($this->getApplication() === self::APPLICATION_VARNISH && $this->getDeviceSplit() !== true) {
            $warnings[] = 'Varnish does not send X-GL-Device (VCL snippet missing or no page rendered yet): every'
                . ' device gets the mobile copy. Run bin/magento greenlight:varnish:vcl for the snippet.';
        }

        if ($this->config->isExperimentSwitchedOn() && !$this->config->isExperimentInPlan()) {
            $warnings[] = 'Split test: not included in your plan. It is paused: every visitor gets the optimized'
                . ' pages, no orders are counted per group. It runs again by itself on a plan with the split test.';
        }

        if ($this->getApplication() === self::APPLICATION_VARNISH
            && ($this->config->isExperimentEnabled() || $this->config->getOffCookies() !== [])
            && $this->getVariantSplit() !== true
        ) {
            $warnings[] = 'Varnish does not send X-GL-Variant (VCL snippet older than 0.4.0, or no page rendered yet):'
                . ' the split test does not run and off cookies are ignored. Install the snippet of'
                . ' bin/magento greenlight:varnish:vcl and flush the cache.';
        }

        return $warnings;
    }
}
