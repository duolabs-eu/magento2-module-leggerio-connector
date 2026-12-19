<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Model\Assets\AssetCleaner;
use DuoLabs\LeggerioConnector\Model\Config;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:assets:clean [--all] — delete local asset files (pub/media/greenlight) by age, or all.
 *
 * With --all, optimized copies that still reference the deleted files show the images broken until they are
 * replaced: delete the stored copies as well (bin/magento greenlight:purge --all).
 */
class AssetsCleanCommand extends Command
{
    public const OPTION_ALL = 'all';

    /**
     * @param AssetCleaner $assetCleaner
     * @param Config $config
     * @param string|null $name
     */
    public function __construct(
        private readonly AssetCleaner $assetCleaner,
        private readonly Config $config,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:assets:clean')
            ->setDescription('Delete local Leggerio images and fonts older than the retention period (or all)')
            ->addOption(self::OPTION_ALL, null, InputOption::VALUE_NONE, 'Delete every file, whatever its age');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $all = (bool)$input->getOption(self::OPTION_ALL);
        $report = $this->assetCleaner->clean($all);
        if ($report['skipped'] !== null) {
            $output->writeln('<error>Not run: ' . $report['skipped'] . '</error>');

            return Cli::RETURN_FAILURE;
        }
        $output->writeln(sprintf(
            'Deleted %d file(s) (%s)%s; %d file(s) kept (%s).',
            $report['deleted'],
            StatusCommand::bytes($report['deletedBytes']),
            $all ? '' : ', not used for ' . $this->config->getAssetsRetentionDays() . ' day(s)',
            $report['files'],
            StatusCommand::bytes($report['bytes'])
        ));
        if ($all && $report['deleted'] > 0) {
            $output->writeln(
                '<comment>Stored copies may still reference deleted files: run'
                . ' bin/magento greenlight:purge --all.</comment>'
            );
        }

        return Cli::RETURN_SUCCESS;
    }
}
