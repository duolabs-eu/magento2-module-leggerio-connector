<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Collects unique cache tags during a request / CLI run and sends them in one purge call at shutdown.
 *
 * More than THRESHOLD unique tags collapse into a single { "all": true } purge.
 *
 * Proxy delivery only: in origin delivery the pages live in this shop and the service has nothing to purge.
 */
class TagBuffer
{
    public const THRESHOLD = 500;

    /**
     * @var array<string, true>
     */
    private array $tags = [];

    /** @var bool */
    private bool $all = false;

    /** @var bool */
    private bool $scheduled = false;

    /**
     * @param Config $config
     * @param ApiClientInterface $apiClient
     * @param ShutdownScheduler $shutdownScheduler
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ApiClientInterface $apiClient,
        private readonly ShutdownScheduler $shutdownScheduler,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Collect cache tags for the purge at shutdown (all pages above THRESHOLD tags).
     *
     * @param array<int|string,mixed> $tags
     * @return void
     */
    public function addTags(array $tags): void
    {
        if (!$this->isActive()) {
            return;
        }
        if (!$this->all) {
            foreach ($tags as $tag) {
                if (is_string($tag) && $tag !== '') {
                    $this->tags[$tag] = true;
                }
            }
            if (count($this->tags) > self::THRESHOLD) {
                $this->all = true;
                $this->tags = [];
            }
        }
        $this->schedule();
    }

    /**
     * Full purge requested; supersedes any collected tags.
     *
     * @return void
     */
    public function addAll(): void
    {
        if (!$this->isActive()) {
            return;
        }
        $this->all = true;
        $this->tags = [];
        $this->schedule();
    }

    /**
     * Send the buffered purge (if any) and empty the buffer. Safe to call repeatedly: a second call is a no-op.
     *
     * @return void
     */
    public function flush(): void
    {
        $all = $this->all;
        $tags = array_map('strval', array_keys($this->tags));
        $this->all = false;
        $this->tags = [];
        $this->scheduled = false;

        if (!$all && $tags === []) {
            return;
        }

        try {
            if ($all) {
                $this->apiClient->purge([], [], true);
            } else {
                $this->apiClient->purge($tags);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: tag buffer flush failed: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Number of tags collected.
     *
     * @return int Number of buffered unique tags (0 when everything is purged)
     */
    public function count(): int
    {
        return count($this->tags);
    }

    /**
     * Whether the purge covers all pages.
     *
     * @return bool
     */
    public function isAll(): bool
    {
        return $this->all;
    }

    /**
     * Whether proxy delivery is active (false when the configuration cannot be read).
     *
     * @return bool
     */
    private function isActive(): bool
    {
        try {
            return $this->config->isEnabled() && !$this->config->isOriginMode();
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot read configuration: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Schedule the purge for the end of the request once.
     *
     * @return void
     */
    private function schedule(): void
    {
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        $this->shutdownScheduler->schedule(function (): void {
            $this->flush();
        });
    }
}
