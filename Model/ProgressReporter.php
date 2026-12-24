<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Assets\AssetStats;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;

/**
 * Builds and sends the module summary (POST /__gl/api/progress). Since 0.3.0 the service answers 200 with
 * {"lease": …} (204 is still accepted); the lease is taken in by the API client. Since 0.3.1 it also reports the
 * stored copies: {"copies": {fresh, stale, expired, bytes}} (an older service ignores the field).
 */
class ProgressReporter
{
    /**
     * @param PageRepository $pageRepository
     * @param WarmupState $warmupState
     * @param Diagnostics $diagnostics
     * @param ApiClientInterface $apiClient
     * @param LicenceState $licenceState
     * @param AssetStats $assetStats
     * @param CopyStore $copyStore
     * @param OriginRoute $originRoute
     * @param CatalogNightInfo $catalogNightInfo
     */
    public function __construct(
        private readonly PageRepository $pageRepository,
        private readonly WarmupState $warmupState,
        private readonly Diagnostics $diagnostics,
        private readonly ApiClientInterface $apiClient,
        private readonly LicenceState $licenceState,
        private readonly AssetStats $assetStats,
        private readonly CopyStore $copyStore,
        private readonly OriginRoute $originRoute,
        private readonly CatalogNightInfo $catalogNightInfo
    ) {
    }

    /**
     * Build the progress report: page states, warm-up, cache, module version, licence, assets and copies.
     *
     * @return array{
     *     pages: array<string, int>,
     *     warmup: array{active: bool, startedAt: string|null, total: int, done: int, errors: int,
     *         lastError: array{status: int, path: string, at: string, by: string|null}|null, route: string},
     *     cache: array{application: string, deviceSplit: bool, searchIndexer: string|null, catalogRules: int|null},
     *     module: string,
     *     licence: array{active: bool, until: string|null},
     *     assets: array{files: int, bytes: int, failedLast: int},
     *     copies: array{fresh: int, stale: int, expired: int, bytes: int}
     * }
     */
    public function build(): array
    {
        return [
            'pages' => $this->pageRepository->countByState(),
            'warmup' => $this->warmupState->get() + ['route' => $this->route()],
            'cache' => [
                'application' => $this->diagnostics->getApplication(),
                'deviceSplit' => $this->diagnostics->getDeviceSplit() === true,
                'searchIndexer' => $this->catalogNightInfo->searchIndexer(),
                'catalogRules' => $this->catalogNightInfo->catalogRules(),
            ],
            'module' => Config::MODULE_VERSION,
            'licence' => $this->licenceState->summary(),
            'assets' => $this->assetStats->summary(),
            'copies' => $this->copies(),
        ];
    }

    /**
     * Copy counts for the progress report (zeros when the table cannot be read).
     *
     * @return array{fresh: int, stale: int, expired: int, bytes: int}
     */
    private function copies(): array
    {
        try {
            $stats = $this->copyStore->stats();
        } catch (\Throwable) {
            // Table missing (module files updated, setup:upgrade not run yet): the report must still go out.
            return ['fresh' => 0, 'stale' => 0, 'expired' => 0, 'bytes' => 0];
        }

        return [
            'fresh' => $stats['fresh'],
            'stale' => $stats['stale'],
            'expired' => $stats['expired'],
            'bytes' => $stats['bytes'],
        ];
    }

    /**
     * Send the progress report to the service.
     *
     * @return ApiResult
     */
    public function send(): ApiResult
    {
        try {
            $payload = $this->build();
        } catch (\Throwable $e) {
            return ApiResult::failure('Cannot build the progress report: ' . $e->getMessage());
        }

        return $this->apiClient->progress($payload);
    }

    /**
     * Route of the module's own requests (OriginRoute::summary()): local, public, mixed, off or unknown.
     *
     * @return string
     */
    private function route(): string
    {
        try {
            return $this->originRoute->summary()['route'];
        } catch (\Throwable) {
            return 'unknown';
        }
    }
}
