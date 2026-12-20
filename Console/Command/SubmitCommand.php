<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Model\AccessToken;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\OriginDelivery;
use DuoLabs\LeggerioConnector\Model\CopyPurger;
use DuoLabs\LeggerioConnector\Model\OriginRoute;
use DuoLabs\LeggerioConnector\Model\PageFetcher;
use DuoLabs\LeggerioConnector\Model\PageSubmitter;
use DuoLabs\LeggerioConnector\Model\StoreHosts;
use DuoLabs\LeggerioConnector\Model\WarmupQueue;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:submit --url=<absolute URL or path>
 *
 * Requests the page from the shop itself as an anonymous visitor, with a one-time token that makes the module
 * send it to the service regardless of its state. The submission happens in that web request after its response.
 *
 * Only URLs on a host of an active store view's base URL (StoreHosts) are requested; any other host is refused with
 * a message (the service would answer 422 invalid_url), as is any URL while the hosts cannot be read.
 */
class SubmitCommand extends Command
{
    private const OPTION_URL = 'url';
    private const TIMEOUT = 30;

    /**
     * @param Config $config
     * @param WarmupQueue $warmupQueue
     * @param AccessToken $accessToken
     * @param PageFetcher $pageFetcher
     * @param StoreHosts $storeHosts
     * @param string|null $name
     * @param OriginRoute|null $originRoute
     * @param CopyPurger|null $copyPurger
     */
    public function __construct(
        private readonly Config $config,
        private readonly WarmupQueue $warmupQueue,
        private readonly AccessToken $accessToken,
        private readonly PageFetcher $pageFetcher,
        private readonly StoreHosts $storeHosts,
        ?string $name = null,
        private readonly ?OriginRoute $originRoute = null,
        private readonly ?CopyPurger $copyPurger = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:submit')
            ->setDescription('Request a page of this shop as an anonymous visitor and send it to Leggerio now')
            ->addOption(
                self::OPTION_URL,
                null,
                InputOption::VALUE_REQUIRED,
                'Absolute URL of a store view, "/path" or "path" (relative to the default store view)'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->config->isOriginActive() || !$this->config->isConfigured()) {
            $output->writeln(
                '<error>Origin delivery is not active: enable the connector, set the service URL and API key.</error>'
            );

            return Cli::RETURN_FAILURE;
        }
        $url = $this->warmupQueue->absolute(trim((string)$input->getOption(self::OPTION_URL)));
        if ($url === null) {
            $output->writeln('<error>Specify --url with an absolute URL or a path.</error>');

            return Cli::RETURN_FAILURE;
        }
        $hosts = $this->storeHosts->getHosts();
        if ($hosts === null) {
            $output->writeln(
                '<error>The hosts of the store views cannot be read (configuration or store table); nothing was'
                . ' sent.</error>'
            );

            return Cli::RETURN_FAILURE;
        }
        if (!StoreHosts::hasHost($url, $hosts)) {
            $output->writeln(sprintf(
                '<error>%s is not on a host of an active store view (%s): not sent. Use a URL of the current base'
                . ' URLs.</error>',
                $url,
                implode(', ', $hosts)
            ));

            return Cli::RETURN_FAILURE;
        }

        // 0.9.1: the stored copy of the page is deleted first, so the page is rendered and sent again and visitors
        // get the original until the new copy is pulled (site 11: a submit with a copy kept the old copy).
        try {
            $deleted = $this->copyPurger?->purgeUrls([$url]) ?? 0;
        } catch (\Throwable $e) {
            $output->writeln('<error>The copy of the page could not be deleted: ' . $e->getMessage() . '</error>');

            return Cli::RETURN_FAILURE;
        }
        $output->writeln(sprintf('Deleted %d stored cop%s of this URL.', $deleted, $deleted === 1 ? 'y' : 'ies'));
        // 0.9.1: the same route as the warm-up; a failed local route is checked again first.
        $this->originRoute?->recheck($url);
        $output->writeln('GET ' . $url);
        $response = $this->pageFetcher->fetch(
            $url,
            PageFetcher::DESKTOP_USER_AGENT,
            $this->accessToken->issue(AccessToken::PURPOSE_SUBMIT),
            self::TIMEOUT
        );
        if ($response['status'] === 0) {
            $output->writeln('<error>Request failed: ' . $response['error'] . '</error>');

            return Cli::RETURN_FAILURE;
        }
        $headers = $response['headers'];
        $submit = $headers[strtolower(OriginDelivery::HEADER_SUBMIT)] ?? null;
        $output->writeln('HTTP ' . $response['status'] . ' (' . ($response['route'] ?? 'public') . ' route)');
        $output->writeln('X-GL-Cache:  ' . ($headers[strtolower(OriginDelivery::HEADER_CACHE)] ?? '-'));
        $output->writeln('X-GL-Ref:    ' . ($headers[strtolower(OriginDelivery::HEADER_REF)] ?? '-'));
        $output->writeln('X-GL-Submit: ' . ($submit ?? '-'));

        if ($submit === PageSubmitter::OUTCOME_SCHEDULED) {
            $output->writeln(
                'Sent to the service after the response; run greenlight:pull in a minute or wait for cron.'
            );

            return Cli::RETURN_SUCCESS;
        }
        if ($submit === null) {
            $output->writeln(
                '<comment>No feedback from the module: the answer came from Varnish or another cache, or the page'
                . ' is not public. With Varnish, purge the page first.</comment>'
            );
        } else {
            $output->writeln('<error>Not sent: ' . $submit . '</error>');
            if ($submit === PageSubmitter::OUTCOME_NO_TAGS) {
                $output->writeln(
                    '<comment>The page came from the built-in page cache without cache tags and none are stored'
                    . ' for it, so its copy could not be invalidated by catalog changes. Clean the page cache for'
                    . ' this page (or wait for it to expire) and run the command again.</comment>'
                );
            }
        }

        return Cli::RETURN_FAILURE;
    }
}
