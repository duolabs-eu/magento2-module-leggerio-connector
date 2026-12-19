<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Model\Assets\AssetCleaner;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\ConsentSync;
use DuoLabs\LeggerioConnector\Model\ResultsPuller;
use DuoLabs\LeggerioConnector\Model\Warmer;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:run — one round of everything the module's cron jobs do (collect optimized pages
 * and panel commands, report progress, warm a batch of pages, once a day delete old local asset files), without
 * Magento's cron scheduler.
 *
 * Meant for a system crontab line on servers where the shop's own cron must not run, e.g. staging:
 *   * * * * * php /path/to/bin/magento greenlight:run >/dev/null 2>&1
 * No other Magento cron job is started by it.
 */
class RunCommand extends Command
{
    /**
     * @param Config $config
     * @param ResultsPuller $resultsPuller
     * @param Warmer $warmer
     * @param AssetCleaner $assetCleaner
     * @param ConsentSync $consentSync
     * @param string|null $name
     */
    public function __construct(
        private readonly Config $config,
        private readonly ResultsPuller $resultsPuller,
        private readonly Warmer $warmer,
        private readonly AssetCleaner $assetCleaner,
        private readonly ConsentSync $consentSync,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:run')
            ->setDescription('Run the Leggerio jobs once (pull results, report, warm pages) without Magento cron');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Files expire by age whatever the module's state; due once a day.
        try {
            $clean = $this->assetCleaner->cleanIfDue();
            if ($clean !== null) {
                $output->writeln(sprintf(
                    'Asset cleanup: deleted %d file(s), %d kept%s',
                    $clean['deleted'],
                    $clean['files'],
                    $clean['skipped'] !== null ? ' (' . $clean['skipped'] . ')' : ''
                ));
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>Asset cleanup failed: ' . $e->getMessage() . '</error>');
        }
        // Client consent (0.8.0): in every delivery mode, like the cron greenlight_consent_sync.
        try {
            $output->writeln('Consent: ' . $this->consentSync->sync());
        } catch (\Throwable $e) {
            $output->writeln('<error>Consent sync failed: ' . $e->getMessage() . '</error>');
        }
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            $output->writeln('Nothing to do: the connector is disabled or not configured.');

            return Cli::RETURN_SUCCESS;
        }
        $pull = $this->resultsPuller->pull();
        $output->writeln(sprintf(
            'Pull: results %d, stored %d, failed %d, dropped %d%s, acknowledged %d, progress report %s',
            $pull['received'],
            $pull['stored'],
            $pull['failed'],
            $pull['dropped'],
            ResultsPuller::droppedReasons($pull['droppedBy'] ?? []),
            $pull['acked'],
            $pull['progress'] ? 'sent' : 'not sent'
        ));
        if ($pull['maintenance'] !== null) {
            $output->writeln('Copies: ' . $pull['maintenance']);
        }
        $assets = $pull['assets'];
        $output->writeln(sprintf(
            'Assets: %d page(s), %d resource(s) local (%d downloaded, %d bytes, %d reused), %d failed, %d skipped'
            . ' (limits)',
            $assets['pages'],
            $assets['files'],
            $assets['downloaded'],
            $assets['bytes'],
            $assets['reused'],
            $assets['failed'],
            $assets['skipped']
        ));
        $licence = $pull['licence'];
        $output->writeln(sprintf(
            'Licence: %s%s',
            $licence['active'] ? 'active' : 'NOT ACTIVE',
            $licence['until'] !== null ? ', valid until ' . $licence['until'] : ''
        ));
        if (!$licence['active']) {
            $output->writeln('<comment>' . $licence['reason'] . '</comment>');
            if ($pull['unlicensed'] > 0) {
                $output->writeln(
                    sprintf('<comment>%d result(s) not stored (no licence).</comment>', $pull['unlicensed'])
                );
            }
        }
        foreach ($pull['commands'] as $command) {
            $output->writeln('Command: ' . $command);
        }
        foreach ($pull['errors'] as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }
        $warm = $this->warmer->run();
        $output->writeln('Warm-up: ' . json_encode($warm, JSON_UNESCAPED_SLASHES));

        return $pull['errors'] === [] ? Cli::RETURN_SUCCESS : Cli::RETURN_FAILURE;
    }
}
