<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\WarmupQueue;
use DuoLabs\LeggerioConnector\Model\WarmupTargets;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:warmup
 *
 * Origin delivery: adds the sitemap URLs of all store views as "pending" pages for the warm-up cron.
 * Proxy delivery (v0.1): sends sitemaps / store base URLs to the proxy warmup queue.
 */
class WarmupCommand extends Command
{
    /**
     * @param ApiClientInterface $apiClient
     * @param WarmupTargets $warmupTargets
     * @param Config $config
     * @param WarmupQueue $warmupQueue
     * @param string|null $name
     */
    public function __construct(
        private readonly ApiClientInterface $apiClient,
        private readonly WarmupTargets $warmupTargets,
        private readonly Config $config,
        private readonly WarmupQueue $warmupQueue,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:warmup')
            ->setDescription(
                'Queue sitemap URLs (or store base URLs) of all store views for warm-up'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->config->isOriginMode()) {
            $added = $this->warmupQueue->seedFromSitemaps();
            $output->writeln(sprintf('Pages queued for warm-up: %d (already known pages are kept).', $added));
            if (!$this->config->isOriginActive()) {
                $output->writeln('<comment>The connector is disabled: the warm-up cron does not run.</comment>');
            }

            return Cli::RETURN_SUCCESS;
        }

        $targets = $this->warmupTargets->collect();
        $exit = Cli::RETURN_SUCCESS;
        $sent = 0;

        foreach ($targets['sitemaps'] as $sitemap) {
            $result = $this->apiClient->warmup([], $sitemap);
            $sent++;
            if ($result->isSuccess()) {
                $output->writeln('Sitemap queued: ' . $sitemap);
            } else {
                $output->writeln('<error>Sitemap failed: ' . $sitemap . ' (' . $result->getError() . ')</error>');
                $exit = Cli::RETURN_FAILURE;
            }
        }

        if ($targets['urls'] !== []) {
            $result = $this->apiClient->warmup($targets['urls']);
            $sent++;
            if ($result->isSuccess()) {
                $output->writeln('URLs queued: ' . implode(', ', $targets['urls']));
            } else {
                $output->writeln('<error>URLs failed (' . $result->getError() . ')</error>');
                $exit = Cli::RETURN_FAILURE;
            }
        }

        if ($sent === 0) {
            $output->writeln('<error>No active store views found.</error>');

            return Cli::RETURN_FAILURE;
        }

        return $exit;
    }
}
