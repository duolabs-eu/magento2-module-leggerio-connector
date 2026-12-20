<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Assets\AssetStats;
use DuoLabs\LeggerioConnector\Model\Assets\StaticUploader;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\CopyStore;
use DuoLabs\LeggerioConnector\Model\DeliveryConfigWatcher;
use DuoLabs\LeggerioConnector\Model\Diagnostics;
use DuoLabs\LeggerioConnector\Model\OriginRoute;
use DuoLabs\LeggerioConnector\Model\PageRepository;
use DuoLabs\LeggerioConnector\Model\WarmupState;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:status
 */
class StatusCommand extends Command
{
    private const FIELDS = ['entries', 'fresh', 'stale', 'queueLength', 'hits', 'misses', 'bypass'];
    private const FACTORY_FIELDS = ['queued', 'processing', 'ready', 'failed24h'];

    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param Diagnostics $diagnostics
     * @param PageRepository $pageRepository
     * @param WarmupState $warmupState
     * @param AssetStats $assetStats
     * @param CopyStore $copyStore
     * @param DeliveryConfigWatcher $deliveryConfigWatcher
     * @param OriginRoute $originRoute
     * @param StaticUploader $staticUploader
     * @param string|null $name
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly Diagnostics $diagnostics,
        private readonly PageRepository $pageRepository,
        private readonly WarmupState $warmupState,
        private readonly AssetStats $assetStats,
        private readonly CopyStore $copyStore,
        private readonly DeliveryConfigWatcher $deliveryConfigWatcher,
        private readonly OriginRoute $originRoute,
        private readonly StaticUploader $staticUploader,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /** 0.9.1: how to rebuild the copy of one page (site 11: cache:clean and a submit kept the old copy). */
    public const REBUILD_HINT = 'bin/magento greenlight:submit --url=<page URL> (deletes its copy, sends the page now;'
        . ' then greenlight:pull)';

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:status')->setDescription('Show Leggerio module and service status');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $origin = $this->config->isOriginMode();
        $output->writeln(sprintf('%-20s %s', 'delivery', $this->config->getDeliveryMode()));
        $output->writeln(sprintf('%-20s %s', 'enabled', $this->config->isEnabled() ? 'yes' : 'no'));

        if ($origin) {
            $this->writeModule($output);
            $output->writeln(sprintf('%-20s %s', 'rebuild one page', self::REBUILD_HINT));
        }

        $result = $this->apiClient->status();
        if (!$result->isSuccess()) {
            $output->writeln(
                '<error>Service status failed: ' . $result->getError() . ' (see var/log/system.log)</error>'
            );

            return Cli::RETURN_FAILURE;
        }

        $data = $result->getData();
        $output->writeln('');
        $output->writeln('Service:');
        if (!$origin) {
            foreach (self::FIELDS as $field) {
                $output->writeln(sprintf('  %-18s %s', $field, $this->scalar($data[$field] ?? null)));
            }
        }
        $factory = is_array($data['factory'] ?? null) ? $data['factory'] : [];
        $output->writeln('  factory:');
        foreach (self::FACTORY_FIELDS as $field) {
            $output->writeln(sprintf('    %-16s %s', $field, $this->scalar($factory[$field] ?? null)));
        }

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Print the module lines: licence, local assets, cache application, device split, split test and field data.
     *
     * @param OutputInterface $output
     * @return void
     */
    private function writeModule(OutputInterface $output): void
    {
        $split = $this->diagnostics->getDeviceSplit();
        try {
            $licence = $this->diagnostics->getLicence();
            $output->writeln(sprintf(
                '%-20s %s%s',
                'licence',
                $licence['active'] ? 'active' : 'NOT ACTIVE',
                $licence['until'] !== null ? ', valid until ' . $licence['until'] : ''
            ));
            if ($licence['reason'] !== null) {
                $output->writeln(sprintf('%-20s %s', '', $licence['reason']));
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>Cannot read the licence state: ' . $e->getMessage() . '</error>');
        }
        $output->writeln(sprintf('%-20s %s', 'local assets', $this->config->isLocalAssets()
            ? 'on, kept ' . $this->config->getAssetsRetentionDays() . ' day(s)'
            : 'off (images and fonts load from the service)'));
        $output->writeln(sprintf('%-20s %s', 'cache application', $this->diagnostics->getApplication()));
        $output->writeln(sprintf(
            '%-20s %s',
            'device split',
            $split === null ? 'unknown (no page rendered yet)' : ($split ? 'on' : 'off (single mobile copy)')
        ));
        $variantSplit = $this->diagnostics->getVariantSplit();
        $output->writeln(sprintf(
            '%-20s %s',
            'split test',
            !$this->config->isExperimentEnabled()
                ? ($this->config->isExperimentSwitchedOn()
                    ? 'not included in your plan (switched on here, paused)'
                    : 'off')
                : ($variantSplit === true
                    ? 'on, ' . $this->config->getHoldoutPercent() . ' % of new visitors get the original pages'
                    : 'configured, but not running (Varnish without the snippet of 0.4.0)')
        ));
        $offCookies = $this->config->getOffCookies();
        $output->writeln(sprintf('%-20s %s', 'off cookies', $offCookies === [] ? 'none' : implode(', ', $offCookies)));
        $output->writeln(sprintf('%-20s %s', 'field data', $this->config->isRumActive()
            ? 'on, ' . $this->config->getRumSample() . ' % of sessions'
            : 'off'));
        foreach ($this->diagnostics->getWarnings() as $warning) {
            $output->writeln('<comment>Warning: ' . $warning . '</comment>');
        }

        try {
            $output->writeln('');
            $output->writeln('Pages:');
            foreach ($this->pageRepository->countByState() as $state => $count) {
                $output->writeln(sprintf('  %-18s %d', $state, $count));
            }
            $copies = $this->copyStore->stats();
            $output->writeln(sprintf(
                'Copies: %d fresh, %d stale (served, refresh pending), %d expired (not served), %d in total, %s'
                . ' compressed HTML',
                $copies['fresh'],
                $copies['stale'],
                $copies['expired'],
                $copies['total'],
                self::bytes($copies['bytes'])
            ));
            $output->writeln($this->baselineLine());
            $output->writeln(sprintf(
                'Full cache flush: copies %s, stale copies served for at most %d hour(s), copy lifetime %s',
                $this->config->isKeepOnFlush() ? 'kept' : 'deleted',
                intdiv($this->config->getStaleMaxSeconds(), 3600),
                $this->config->getCopyLifetimeSeconds() > 0
                    ? intdiv($this->config->getCopyLifetimeSeconds(), 3600) . ' hour(s)'
                    : 'unlimited'
            ));
            $warmup = $this->warmupState->get();
            $output->writeln(sprintf(
                'Warm-up: %s, %d of %d done%s, %d page(s) per minute',
                $warmup['active'] ? 'running' : 'idle',
                $warmup['done'],
                $warmup['total'],
                $warmup['startedAt'] ? ', started ' . $warmup['startedAt'] : '',
                $this->config->getWarmupPagesPerMinute()
            ));
            foreach ($this->zeroTouchLines($warmup) as $line) {
                $output->writeln($line);
            }
            $assets = $this->assetStats->get();
            $output->writeln(sprintf(
                'Local assets: %d file(s), %s, %d failed in the last pull, last cleanup %s',
                $assets['files'],
                self::bytes($assets['bytes']),
                $assets['failedLast'],
                $assets['cleanedAt'] !== null ? gmdate('Y-m-d\TH:i:s\Z', $assets['cleanedAt']) : 'never'
            ));
        } catch (\Throwable $e) {
            $output->writeln('<error>Cannot read page state: ' . $e->getMessage() . ' (run setup:upgrade?)</error>');
        }
    }

    /**
     * Status line of the delivery settings fingerprint baseline.
     *
     * Fingerprint baseline after the update from a module version without it (DeliveryConfigWatcher): until it is
     * done the service URL must not change, since copies without a fingerprint are judged by their HTML only.
     *
     * @return string
     */
    private function baselineLine(): string
    {
        if ($this->deliveryConfigWatcher->isRecorded()) {
            return 'Settings baseline: done';
        }
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            // DeliveryConfigWatcher::check() does nothing then: no copy is checked, nothing is in progress.
            return 'Settings baseline: not running (origin delivery inactive)';
        }
        $unchecked = $this->copyStore->countUnstamped();

        return sprintf(
            'Settings baseline: in progress, %d stored cop%s not checked yet (up to %d per pull); do not change the'
            . ' service URL before it is done',
            $unchecked,
            $unchecked === 1 ? 'y' : 'ies',
            CopyStore::BASELINE_BATCH * CopyStore::BASELINE_BATCHES
        );
    }

    /**
     * Format a byte count as KB or MB.
     *
     * @param int $bytes
     * @return string
     */
    public static function bytes(int $bytes): string // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        return $bytes >= 1048576 ? sprintf('%.1f MB', $bytes / 1048576) : sprintf('%d KB', (int)ceil($bytes / 1024));
    }

    /**
     * Format a scalar value for printing ("n/a" for anything else).
     *
     * @param mixed $value
     * @return string
     */
    private function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string)$value : 'n/a';
    }

    /**
     * 0.9.0: route of the own requests, why the shop refused the warm-up, static files sent for the render.
     *
     * @param array<string, mixed> $warmup WarmupState::get()
     * @return string[]
     */
    private function zeroTouchLines(array $warmup): array
    {
        $route = $this->originRoute->summary();
        $hosts = [];
        foreach ($route['hosts'] as $host => $state) {
            $hosts[] = $host . ' ' . ($state['ok']
                    ? 'local' . ($state['insecure'] ? ' (certificate not verified)' : '')
                    : 'public (' . (string)$state['reason'] . ', next check '
                        . gmdate('Y-m-d H:i', (int)($state['nextProbeAt'] ?? 0)) . ' UTC)');
        }
        $lines = [sprintf(
            'Warm-up route: %s%s',
            $route['route'],
            $hosts !== [] ? ' - ' . implode(', ', $hosts) : ''
        )];
        $last = $warmup['lastError'] ?? null;
        if (is_array($last)) {
            $lines[] = sprintf(
                'Warm-up errors: %d in this run, last %s %s at %s%s',
                (int)($warmup['errors'] ?? 0),
                (int)$last['status'] === 0 ? 'no answer' : 'HTTP ' . (int)$last['status'],
                (string)$last['path'],
                (string)$last['at'],
                ($last['by'] ?? null) === 'cloudflare' ? ' (Cloudflare)' : ''
            );
        }
        $usage = $this->staticUploader->usage();
        if ($usage['files'] > 0 || $usage['limit']) {
            $lines[] = sprintf(
                'Static files sent for the render: %d, %s (static version %s)%s',
                $usage['files'],
                self::bytes($usage['bytes']),
                (string)$usage['version'],
                $usage['limit'] ? ' - assets limit reached' : ''
            );
        }

        return $lines;
    }
}
