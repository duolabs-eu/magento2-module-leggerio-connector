<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Assets\AssetLocalizer;
use DuoLabs\LeggerioConnector\Model\Assets\AssetStats;
use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Psr\Log\LoggerInterface;

/**
 * Pulls finished results and panel commands from the service, stores copies, executes commands and acknowledges.
 *
 * Repeats while the service says "more", within a 40 s budget. Results whose page row is gone or whose sourceHash
 * differs from the row (the page changed meanwhile) are dropped but acknowledged. The same holds for a page
 * invalidated while its result was processed: the copy and the "ready" state are written under a row lock that
 * still shows the invalidation generation read first (PageRepository::claimResult()). With Varnish, every page that
 * got a new copy is purged so the next request renders it and receives the copy; after the pull up to
 * VarnishPrimer::MAX_PAGES of them are requested once as a visitor within what is left of the pull's time budget, so
 * Varnish holds the copy again (0.8.2).
 *
 * Before a copy is stored, its optimized images and fonts are downloaded into pub/media/greenlight and referenced
 * locally (AssetLocalizer, setting greenlight/assets/local); a failed resource keeps its service URL. Copies are
 * stored in greenlight_copy (CopyStore) with the static version of the submitted page.
 *
 * Each pull first compares the delivery settings (Config::getDeliveryFingerprint(): service URL, field data script,
 * local assets) with the ones recorded by the last pull (DeliveryConfigWatcher): a change cleans the page cache, marks
 * every page stale and deletes the copies made under the old settings. A result for a submission sent under other
 * settings is dropped; a stored copy records the current fingerprint.
 *
 * Each pull then runs a full refresh when a post-commit invalidation could not be applied (FullRefreshMarker, see
 * StaleMarker), then checks for page cache flushes that dispatched no event (FlushDetector, handled like a full flush)
 * and then lets StaticContentMigrator keep or delete copies of another static content version (bounded, resumed by
 * the next pull). The content hashes of the static files a stored copy refers to are recorded for that.
 *
 * Licence: results are polled in any case (every response renews the lease), but without an active lease nothing
 * is stored: received results are acknowledged and dropped (the page is sent again once the licence is back),
 * panel commands are still executed.
 *
 * A result with the error invalid_url (the service does not accept the page's URL for the site, e.g. a row of the old
 * domain; 0.4.10) removes the row with its copies (PageRemover) instead of marking it failed; one notice per pull
 * gives the count. Other errors mark the page failed as before.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ResultsPuller
{
    public const BATCH_LIMIT = 20;
    public const TIME_BUDGET = 40.0;

    /**
     * @param Config $config
     * @param ApiClientInterface $apiClient
     * @param PageRepository $pageRepository
     * @param CopyStore $copyStore
     * @param CommandExecutor $commandExecutor
     * @param ProgressReporter $progressReporter
     * @param VarnishPurger $varnishPurger
     * @param DeviceDetector $deviceDetector
     * @param Clock $clock
     * @param LicenceState $licenceState
     * @param AssetLocalizer $assetLocalizer
     * @param AssetStats $assetStats
     * @param FlushDetector $flushDetector
     * @param StaleMarker $staleMarker
     * @param LoggerInterface $logger
     * @param DeliveryConfigWatcher $deliveryConfigWatcher
     * @param StaticContentMigrator $staticContent
     * @param PageRemover $pageRemover
     * @param VarnishPrimer $varnishPrimer
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly Config $config,
        private readonly ApiClientInterface $apiClient,
        private readonly PageRepository $pageRepository,
        private readonly CopyStore $copyStore,
        private readonly CommandExecutor $commandExecutor,
        private readonly ProgressReporter $progressReporter,
        private readonly VarnishPurger $varnishPurger,
        private readonly DeviceDetector $deviceDetector,
        private readonly Clock $clock,
        private readonly LicenceState $licenceState,
        private readonly AssetLocalizer $assetLocalizer,
        private readonly AssetStats $assetStats,
        private readonly FlushDetector $flushDetector,
        private readonly StaleMarker $staleMarker,
        private readonly LoggerInterface $logger,
        private readonly DeliveryConfigWatcher $deliveryConfigWatcher,
        private readonly StaticContentMigrator $staticContent,
        private readonly PageRemover $pageRemover,
        private readonly VarnishPrimer $varnishPrimer
    ) {
    }

    /**
     * Rows removed after an invalid_url result in the current pull (one notice per pull).
     *
     * @var int
     */
    private int $invalidUrlRemoved = 0;

    /**
     * Asset counters of the current pull.
     *
     * @var array{pages: int, files: int, downloaded: int, bytes: int, reused: int, failed: int, skipped: int}
     */
    private array $assets = [];

    /**
     * Pull optimization results and commands from the service and store the copies; returns a report.
     *
     * @return array{
     *     batches: int, received: int, stored: int, dropped: int, failed: int, unlicensed: int, acked: int,
     *     commands: string[], errors: string[], progress: bool, maintenance: string|null,
     *     assets: array{pages: int, files: int, downloaded: int, bytes: int, reused: int, failed: int, skipped: int},
     *     licence: array{active: bool, until: string|null, reason: string|null}
     * }
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function pull(): array
    {
        $this->invalidUrlRemoved = 0;
        $this->assets = [
            'pages' => 0, 'files' => 0, 'downloaded' => 0, 'bytes' => 0, 'reused' => 0, 'failed' => 0, 'skipped' => 0,
        ];
        $report = [
            'batches' => 0, 'received' => 0, 'stored' => 0, 'dropped' => 0, 'failed' => 0, 'unlicensed' => 0,
            'acked' => 0, 'commands' => [], 'errors' => [], 'progress' => false, 'maintenance' => null,
            'assets' => $this->assets, 'licence' => ['active' => false, 'until' => null, 'reason' => null],
        ];
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            $report['errors'][] = 'Origin delivery is not active (enabled, delivery "origin", service URL and key).';

            return $this->finish($report);
        }

        $report['maintenance'] = $this->maintainCopies();
        $start = $this->clock->monotonic();
        $purged = [];
        while (true) {
            if ($report['batches'] > 0 && $this->clock->monotonic() - $start >= self::TIME_BUDGET) {
                break;
            }
            $result = $this->apiClient->results(self::BATCH_LIMIT);
            if (!$result->isSuccess()) {
                $report['errors'][] = 'results: ' . $result->getError();
                break;
            }
            $data = $result->getData();
            $items = $this->listOf($data['items'] ?? null);
            $commands = $this->listOf($data['commands'] ?? null);

            // The response itself carried a lease: decide after it was taken in.
            $licensed = $this->licenceState->isActive();
            $ids = [];
            $purge = [];
            $retryLater = false;
            foreach ($items as $item) {
                $report['received']++;
                $outcome = $licensed ? $this->processItem($item, $purge) : 'unlicensed';
                if ($outcome === null) {
                    $report['errors'][] = 'result could not be stored, it will be delivered again';
                    $retryLater = true;
                    continue;
                }
                $report[$outcome]++;
                if (is_string($item['id'] ?? null) && $item['id'] !== '') {
                    $ids[] = $item['id'];
                }
            }
            $commandIds = [];
            foreach ($commands as $command) {
                try {
                    $report['commands'][] = $this->commandExecutor->execute($command);
                } catch (\Throwable $e) {
                    $this->logger->error('Leggerio: command failed: ' . $e->getMessage(), ['exception' => $e]);
                    $report['commands'][] = 'command failed: ' . $e->getMessage();
                }
                if (is_string($command['id'] ?? null) && $command['id'] !== '') {
                    $commandIds[] = $command['id'];
                }
            }
            if ($purge !== []) {
                if ($this->varnishPurger->purgePages(array_keys($purge)) !== []) {
                    $purged += $purge;
                }
            }
            $report['batches']++;

            if ($ids !== [] || $commandIds !== []) {
                $ack = $this->apiClient->ack($ids, $commandIds);
                if (!$ack->isSuccess()) {
                    $report['errors'][] = 'ack: ' . $ack->getError();
                    break;
                }
                $report['acked'] += count($ids);
            }
            if (!$licensed || $retryLater || ($data['more'] ?? false) !== true
                || ($items === [] && $commands === [])
            ) {
                break;
            }
        }

        if ($purged !== []) {
            try {
                // Within the pull's own budget: pull and priming together never exceed TIME_BUDGET.
                $this->varnishPrimer->prime(
                    array_map('strval', array_keys($purged)),
                    max(0.0, self::TIME_BUDGET - ($this->clock->monotonic() - $start))
                );
            } catch (\Throwable $e) {
                $this->logger->info('Leggerio: putting optimized pages back into Varnish failed: ' . $e->getMessage());
            }
        }
        if ($this->invalidUrlRemoved > 0) {
            $this->logger->notice(sprintf(
                'Leggerio: removed %d page entr%s the service refused as not on the site\'s host (invalid_url).',
                $this->invalidUrlRemoved,
                $this->invalidUrlRemoved === 1 ? 'y' : 'ies'
            ));
        }
        if ($this->assets['pages'] > 0) {
            try {
                $this->assetStats->recordPull(
                    $this->assets['downloaded'],
                    $this->assets['bytes'],
                    $this->assets['failed']
                );
            } catch (\Throwable $e) {
                $this->logger->warning('Leggerio: cannot save asset counters: ' . $e->getMessage());
            }
        }
        $report['progress'] = $this->progressReporter->send()->isSuccess();

        return $this->finish($report);
    }

    /**
     * First changed delivery settings (DeliveryConfigWatcher), then a full refresh requested by a failed post-commit
     * invalidation (FullRefreshMarker, see StaleMarker), then flush without event since the last pull, then copies of
     * another static content version (StaticContentMigrator). Never fails the pull; a failed step is retried by the
     * next pull (the recorded settings and the marker are updated only after success).
     *
     * @return string|null What was done
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     */
    private function maintainCopies(): ?string
    {
        $done = [];
        $refreshed = false;
        try {
            $change = $this->deliveryConfigWatcher->check();
            if ($change !== null && $change['changed'] !== []) {
                $refreshed = true;
                $done[] = sprintf(
                    'delivery settings changed (%s): page cache cleaned, %d copies deleted, %d page(s) to refresh',
                    implode(', ', $change['changed']),
                    $change['deleted'],
                    $change['pages']
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: delivery settings check failed, retried by the next pull: '
                . $e->getMessage(), ['exception' => $e]);
            $done[] = 'delivery settings check failed (retried by the next pull): ' . $e->getMessage();
        }
        try {
            $refresh = $this->staleMarker->applyPendingFullRefresh();
            if ($refresh !== null) {
                $refreshed = true;
                $done[] = sprintf(
                    'full refresh after a failed invalidation: %d copies marked stale, %d deleted, %d page(s) to'
                    . ' refresh',
                    $refresh['stale'],
                    $refresh['deleted'],
                    $refresh['pages']
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: full refresh failed, retried by the next pull: ' . $e->getMessage(), [
                'exception' => $e,
            ]);
            $done[] = 'full refresh failed (retried by the next pull): ' . $e->getMessage();
        }
        try {
            $check = $this->flushDetector->check();
            if ($check === FlushDetector::RESULT_FLUSH && !$refreshed) {
                $flush = $this->staleMarker->applyFullFlush();
                $done[] = sprintf(
                    'page cache flush noticed: %d copies marked stale, %d deleted, %d page(s) to refresh',
                    $flush['stale'],
                    $flush['deleted'],
                    $flush['pages']
                );
            } elseif ($check === FlushDetector::RESULT_VERSION) {
                $done[] = 'static content version changed';
            }
            $migration = $this->staticContent->migrate();
            if ($migration !== null) {
                $done[] = $this->describeMigration($migration);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: copy maintenance failed: ' . $e->getMessage(), ['exception' => $e]);
            $done[] = 'copy maintenance failed: ' . $e->getMessage();
        }

        return $done === [] ? null : implode('; ', $done);
    }

    /**
     * Describe the outcome of the static content migration for the pull report.
     *
     * @param array{kept:int,deleted:int,pending:bool,fallback:bool,waiting:bool} $migration
     * @return string
     */
    private function describeMigration(array $migration): string
    {
        if ($migration['waiting']) {
            return 'copies of the previous static version wait until the deployment is '
                . StaticContentMigrator::SETTLE_SECONDS . ' s old';
        }
        if ($migration['fallback']) {
            return sprintf(
                'static files cannot be read: %d copies of another static version deleted',
                $migration['deleted']
            );
        }

        return sprintf(
            'copies of another static version: %d kept (static files unchanged), %d deleted%s',
            $migration['kept'],
            $migration['deleted'],
            $migration['pending'] ? ', the rest continues with the next pull' : ''
        );
    }

    /**
     * Add the asset counts and the licence state to the pull report.
     *
     * @param array<string,mixed> $report
     * @return array<string, mixed>
     */
    private function finish(array $report): array
    {
        $report['assets'] = $this->assets;
        try {
            $summary = $this->licenceState->summary();
            $report['licence'] = $summary + ['reason' => $summary['active'] ? null : $this->licenceState->reason()];
        } catch (\Throwable $e) {
            $report['licence'] = ['active' => false, 'until' => null, 'reason' => $e->getMessage()];
        }

        return $report;
    }

    /**
     * Download the page's images and fonts and point the HTML at the local copies. Never fails the result.
     *
     * @param string $html
     * @param int|null $storeId
     * @return string
     */
    private function localizeAssets(string $html, ?int $storeId): string
    {
        try {
            if (!$this->config->isLocalAssets()) {
                return $html;
            }
            $result = $this->assetLocalizer->localize($html, $this->config->getServiceUrl(), $storeId);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: local assets skipped: ' . $e->getMessage(), ['exception' => $e]);

            return $html;
        }
        if ($result['error'] !== null) {
            $this->logger->warning('Leggerio: local assets skipped: ' . $result['error']);
        }
        $this->assets['pages']++;
        foreach (['files', 'downloaded', 'bytes', 'reused', 'failed', 'skipped'] as $key) {
            $this->assets[$key] += $result['stats'][$key];
        }

        return $result['html'];
    }

    /**
     * Store one result item; returns its outcome, or null when it must be delivered again.
     *
     * @param array<string,mixed> $item
     * @param array<string,true> $purge Refs that got a new copy
     * @return string|null "stored", "failed" or "dropped"; null when it must be delivered again (not acked)
     */
    private function processItem(array $item, array &$purge): ?string
    {
        $ref = $item['ref'] ?? null;
        $sourceHash = $item['sourceHash'] ?? null;
        if (!is_string($item['id'] ?? null) || $item['id'] === ''
            || !is_string($ref) || $ref === '' || !is_string($sourceHash) || $sourceHash === ''
        ) {
            return 'dropped';
        }
        try {
            $row = $this->pageRepository->get($ref);
            // Only the answer to the submit that is on record: the page may have been invalidated (stale)
            // or submitted again in the meantime, and then this result describes outdated content.
            if ($row === null || $row['source_hash'] !== $sourceHash
                || $row['state'] === PageRepository::STATE_STALE
            ) {
                return 'dropped';
            }
            // Sent under other delivery settings (e.g. the old service URL): the copy may embed the old service host.
            $fingerprint = $this->config->getDeliveryFingerprint();
            $sentUnder = $row['config_fingerprint'] ?? null;
            if (is_string($sentUnder) && $sentUnder !== '' && $fingerprint !== '' && $sentUnder !== $fingerprint) {
                return 'dropped';
            }
            $now = $this->clock->now();
            $generation = (int)($row['generation'] ?? 0);
            if (($item['error'] ?? null) === PageSubmitter::ERROR_INVALID_URL) {
                $this->pageRemover->remove($ref);
                $this->invalidUrlRemoved++;

                return 'dropped';
            }
            if (isset($item['error'])) {
                $this->logger->info(sprintf(
                    'Leggerio: optimization of %s failed: %s %s',
                    LogUrl::strip($row['url']),
                    is_string($item['error']) ? $item['error'] : 'error',
                    is_string($item['message'] ?? null) ? $item['message'] : ''
                ));
                return $this->pageRepository->markFailedIfCurrent($ref, $now, $sourceHash, $generation)
                    ? 'failed'
                    : 'dropped';
            }
            $device = $this->deviceDetector->normalize($item['device'] ?? null);
            $html = $item['html'] ?? null;
            if ($device === null || !is_string($html) || $html === '') {
                return 'dropped';
            }
            $applied = is_array($item['applied'] ?? null)
                ? array_values(array_filter($item['applied'], 'is_string'))
                : [];
            // Slow (downloads): an invalidation may happen meanwhile, the claim below notices it.
            $html = $this->localizeAssets($html, isset($row['store_id']) ? (int)$row['store_id'] : null);
            $assetVersion = null;
            try {
                $claimed = $this->pageRepository->claimResult(
                    $ref,
                    $sourceHash,
                    $generation,
                    function (array $current) use (
                        $ref,
                        $device,
                        $html,
                        $sourceHash,
                        $applied,
                        $now,
                        $fingerprint,
                        &$assetVersion
                    ): void {
                        $this->pageRepository->markDeviceReady($ref, $device, $now, true, $current);
                        $assetVersion = $current['asset_version'] ?? null;
                        // Table only: the fast layer is not transactional (see CopyStore::storeInTable()).
                        $this->copyStore->storeInTable(
                            $ref,
                            $device,
                            $html,
                            $sourceHash,
                            $applied,
                            $assetVersion,
                            $now,
                            $fingerprint !== '' ? $fingerprint : null
                        );
                    }
                );
            } catch (\Throwable $e) {
                // The writer does not touch the fast layer, but a request may have refilled it with the previous
                // copy meanwhile; dropping the entry is always safe (the next request refills it from the table).
                $this->copyStore->forgetFast($ref, $device);
                throw $e;
            }
            if (!$claimed) {
                return 'dropped';
            }
            // A request refilling the fast layer before the commit still saw the previous copy row, passed its check
            // and may have written the previous copy. Dropping the entry after the commit is always safe: the next
            // request refills it from the table.
            $this->copyStore->forgetFast($ref, $device);
            $purge[$ref] = true;
            $this->staticContent->record($html, is_string($assetVersion) ? $assetVersion : null);

            return 'stored';
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot store a result: ' . $e->getMessage(), ['exception' => $e]);

            return null;
        }
    }

    /**
     * The array items of a list (empty for anything else).
     *
     * @param mixed $value
     * @return array<int, array<string, mixed>>
     */
    private function listOf(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_array'));
    }
}
