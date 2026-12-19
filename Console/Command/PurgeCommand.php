<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\CopyPurger;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:purge [--all] [--tag=...] [--url=...]
 *
 * Origin delivery: deletes optimized copies from the shop (table greenlight_copy and the greenlight_pages cache).
 * Proxy delivery: purges the Greenlight proxy cache.
 */
class PurgeCommand extends Command
{
    private const OPTION_ALL = 'all';
    private const OPTION_TAG = 'tag';
    private const OPTION_URL = 'url';

    /**
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param CopyPurger $copyPurger
     * @param string|null $name
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly CopyPurger $copyPurger,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:purge')
            ->setDescription(
                'Delete optimized copies: all, by cache tag or by URL'
            )
            ->addOption(self::OPTION_ALL, null, InputOption::VALUE_NONE, 'Purge everything')
            ->addOption(
                self::OPTION_TAG,
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Cache tag (repeatable)'
            )
            ->addOption(
                self::OPTION_URL,
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Exact URL (repeatable)'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $all = (bool)$input->getOption(self::OPTION_ALL);
        $tags = array_values(array_filter(array_map('strval', (array)$input->getOption(self::OPTION_TAG)), 'strlen'));
        $urls = array_values(array_filter(array_map('strval', (array)$input->getOption(self::OPTION_URL)), 'strlen'));

        if (!$all && $tags === [] && $urls === []) {
            $output->writeln('<error>Specify --all, --tag or --url.</error>');

            return Cli::RETURN_FAILURE;
        }

        if ($this->config->isOriginMode()) {
            return $this->purgeCopies($output, $all, $tags, $urls);
        }

        $result = $this->apiClient->purge($tags, $urls, $all);
        if (!$result->isSuccess()) {
            $output->writeln('<error>Purge failed: ' . $result->getError() . ' (see var/log/system.log)</error>');

            return Cli::RETURN_FAILURE;
        }

        $data = $result->getData();
        $output->writeln(sprintf(
            'Purged: %d, queued for rebuild: %d',
            (int)($data['purged'] ?? 0),
            (int)($data['queued'] ?? 0)
        ));

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Delete the optimized copies (all, by tags or by URLs) and print the result.
     *
     * @param OutputInterface $output
     * @param bool $all
     * @param string[] $tags
     * @param string[] $urls
     * @return int
     */
    private function purgeCopies(OutputInterface $output, bool $all, array $tags, array $urls): int
    {
        try {
            if ($all) {
                $output->writeln(sprintf(
                    'Deleted %d optimized copies; all pages will be optimized again.',
                    $this->copyPurger->purgeAll()
                ));

                return Cli::RETURN_SUCCESS;
            }
            if ($tags !== []) {
                $output->writeln(sprintf(
                    'Deleted the copies of %d page(s) with these tags.',
                    $this->copyPurger->purgeTags($tags)
                ));
            }
            if ($urls !== []) {
                $output->writeln(sprintf(
                    'Deleted %d copies of these URLs (exact absolute URLs, as submitted).',
                    $this->copyPurger->purgeUrls($urls)
                ));
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>Purge failed: ' . $e->getMessage() . ' (run setup:upgrade?)</error>');

            return Cli::RETURN_FAILURE;
        }

        return Cli::RETURN_SUCCESS;
    }
}
