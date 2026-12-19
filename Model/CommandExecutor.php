<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Executes panel commands delivered in GET /__gl/api/results ("warmup", "resubmit_all", "purge").
 *
 * "purge" deletes optimized copies for real: all of them, or only those of "urls" when the command lists URLs.
 */
class CommandExecutor
{
    public const TYPE_WARMUP = 'warmup';
    public const TYPE_RESUBMIT_ALL = 'resubmit_all';
    public const TYPE_PURGE = 'purge';

    /**
     * @param WarmupQueue $warmupQueue
     * @param CopyPurger $copyPurger
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly WarmupQueue $warmupQueue,
        private readonly CopyPurger $copyPurger,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run one command from the service (warm-up or purge) and describe what was done.
     *
     * @param array<string,mixed> $command
     * @return string Human-readable outcome; unknown types are reported and skipped (still acknowledged)
     */
    public function execute(array $command): string
    {
        $type = is_string($command['type'] ?? null) ? $command['type'] : '';
        switch ($type) {
            case self::TYPE_WARMUP:
                $added = 0;
                if (($command['sitemap'] ?? false) === true) {
                    $added += $this->warmupQueue->seedFromSitemaps();
                }
                if (is_array($command['urls'] ?? null)) {
                    $added += $this->warmupQueue->seedUrls($command['urls']);
                }

                return sprintf('warmup: %d page(s) queued', $added);
            case self::TYPE_RESUBMIT_ALL:
                return sprintf('resubmit_all: %d page(s) marked stale', $this->warmupQueue->resubmitAll());
            case self::TYPE_PURGE:
                if (is_array($command['urls'] ?? null) && $command['urls'] !== []) {
                    $urls = [];
                    foreach ($command['urls'] as $url) {
                        $absolute = is_string($url) ? $this->warmupQueue->absolute(trim($url)) : null;
                        if ($absolute !== null) {
                            $urls[] = $absolute;
                        }
                    }

                    return sprintf(
                        'purge: %d copies of %d URL(s) deleted',
                        $this->copyPurger->purgeUrls($urls),
                        count($urls)
                    );
                }

                return sprintf('purge: %d copies deleted', $this->copyPurger->purgeAll());
            default:
                $this->logger->warning(sprintf('Leggerio: unknown command type "%s" ignored.', $type));

                return sprintf('unknown command "%s" ignored', $type);
        }
    }
}
