<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Model\ResultsPuller;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:pull — what the greenlight_pull_results cron does, by hand.
 */
class PullCommand extends Command
{
    /**
     * @param ResultsPuller $resultsPuller
     * @param string|null $name
     */
    public function __construct(
        private readonly ResultsPuller $resultsPuller,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:pull')
            ->setDescription('Fetch optimized pages and panel commands from Leggerio (origin delivery)');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $report = $this->resultsPuller->pull();
        $output->writeln(sprintf(
            'Batches: %d, results: %d, stored: %d, failed: %d, dropped: %d%s, acknowledged: %d%s',
            $report['batches'],
            $report['received'],
            $report['stored'],
            $report['failed'],
            $report['dropped'],
            ResultsPuller::droppedReasons($report['droppedBy'] ?? []),
            $report['acked'],
            ($report['promoted'] ?? 0) > 0 ? sprintf(', parked copies used: %d', $report['promoted']) : ''
        ));
        foreach ($report['commands'] as $command) {
            $output->writeln('Command: ' . $command);
        }
        $assets = $report['assets'];
        $output->writeln(sprintf(
            'Assets: %d resource(s) local (%d downloaded, %d bytes, %d reused), %d failed, %d skipped (limits)',
            $assets['files'],
            $assets['downloaded'],
            $assets['bytes'],
            $assets['reused'],
            $assets['failed'],
            $assets['skipped']
        ));
        $licence = $report['licence'];
        $output->writeln(sprintf(
            'Licence: %s%s',
            $licence['active'] ? 'active' : 'NOT ACTIVE',
            $licence['until'] !== null ? ', valid until ' . $licence['until'] : ''
        ));
        if (!$licence['active'] && $licence['reason'] !== null) {
            $output->writeln('<comment>' . $licence['reason'] . '</comment>');
        }
        $output->writeln('Progress report: ' . ($report['progress'] ? 'sent' : 'not sent'));
        foreach ($report['errors'] as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }

        return $report['errors'] === [] ? Cli::RETURN_SUCCESS : Cli::RETURN_FAILURE;
    }
}
