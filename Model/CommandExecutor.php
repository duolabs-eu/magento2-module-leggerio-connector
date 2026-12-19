<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Assets\StaticUploader;
use Psr\Log\LoggerInterface;

/**
 * Executes panel commands delivered in GET /__gl/api/results ("warmup", "resubmit_all", "purge").
 *
 * "purge" deletes optimized copies for real: all of them, or only those of "urls" when the command lists URLs.
 * "upload_assets" (0.9.0) sends the listed pub/static files to the service (StaticUploader); its outcome goes back
 * with the command's ack (lastResult()).
 */
class CommandExecutor
{
    public const TYPE_WARMUP = 'warmup';
    public const TYPE_RESUBMIT_ALL = 'resubmit_all';
    public const TYPE_PURGE = 'purge';

    /**
     * Outcome of the last command for its ack (upload_assets), or null.
     *
     * @var array<string, mixed>|null
     */
    private ?array $lastResult = null;

    /**
     * @param WarmupQueue $warmupQueue
     * @param CopyPurger $copyPurger
     * @param LoggerInterface $logger
     * @param StaticUploader $staticUploader
     */
    public function __construct(
        private readonly WarmupQueue $warmupQueue,
        private readonly CopyPurger $copyPurger,
        private readonly LoggerInterface $logger,
        private readonly StaticUploader $staticUploader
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
        $this->lastResult = null;
        switch ($type) {
            case StaticUploader::TYPE:
                $result = $this->staticUploader->upload($command);
                $this->lastResult = $result;

                return sprintf(
                    'upload_assets: %d sent, %d missing, %d refused, %d later%s',
                    count($result['uploaded']),
                    count($result['missing']),
                    count($result['refused']),
                    count($result['deferred']),
                    ($result['unlicensed'] ?? false) ? ' (licence not active)' : ($result['limit'] ? ' (assets limit)' : '')
                );
            case self::TYPE_WARMUP:
                // 0.8.11: the listed URLs first, then the sitemap (the service lists the pages it wants first).
                $added = 0;
                if (is_array($command['urls'] ?? null)) {
                    $added += $this->warmupQueue->seedUrls($command['urls']);
                }
                if (($command['sitemap'] ?? false) === true) {
                    $added += $this->warmupQueue->seedFromSitemaps();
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

    /**
     * Outcome of the last executed command to send with its ack, or null (all commands but upload_assets).
     *
     * @return array<string, mixed>|null
     */
    public function lastResult(): ?array
    {
        return $this->lastResult;
    }
}
