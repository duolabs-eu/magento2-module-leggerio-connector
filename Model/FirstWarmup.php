<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Licence\LicenceState;
use Magento\Framework\App\MaintenanceMode;
use Magento\Framework\FlagManager;
use Psr\Log\LoggerInterface;

/**
 * 0.9.1: the first warm-up starts by itself (owner goal: a before/after pair within 10 minutes of the install, every
 * typical page within an hour). Until 0.9.0 a new shop without visitors stayed without copies until someone ran
 * greenlight:warmup or the panel's warm-up button.
 *
 * Run by the warm-up cron before its batch. It seeds the sitemaps (home page of every store view first, see
 * WarmupQueue::seedFromSitemaps()) once, when all of these hold:
 * - origin delivery is active and configured (API key) and the licence is active;
 * - Pages per Minute is above 0 (0 switches the warm-up off);
 * - no warm-up was ever started on this shop (WarmupState startedAt is empty, or the only one had no page: a cache
 *   flush before 0.9.1's fix started an empty one);
 * - the shop is not in maintenance mode (bin/magento maintenance:enable);
 * - the shop has no copies yet (no page "ready" or "stale"): an updated shop that already has copies is left as it is.
 * When nothing could be seeded (sitemap and hosts not readable) it tries again after 10 minutes, then with a pause
 * doubled every time, up to a day (security review 0.9.1).
 */
class FirstWarmup
{
    public const FLAG_CODE = 'greenlight_first_warmup';
    public const RETRY_AFTER = 600;
    public const RETRY_MAX = 86400;

    /**
     * @param Config $config
     * @param LicenceState $licenceState
     * @param WarmupState $warmupState
     * @param WarmupQueue $warmupQueue
     * @param PageRepository $pageRepository
     * @param FlagManager $flagManager
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param MaintenanceMode $maintenanceMode
     */
    public function __construct(
        private readonly Config $config,
        private readonly LicenceState $licenceState,
        private readonly WarmupState $warmupState,
        private readonly WarmupQueue $warmupQueue,
        private readonly PageRepository $pageRepository,
        private readonly FlagManager $flagManager,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly MaintenanceMode $maintenanceMode
    ) {
    }

    /**
     * Start the shop's first warm-up when it is due; the pages added (0 when not due). Never throws.
     *
     * @return int
     */
    public function startIfDue(): int
    {
        try {
            if (!$this->config->isOriginActive() || !$this->config->isConfigured()
                || !$this->licenceState->isActive() || $this->config->getWarmupPagesPerMinute() <= 0
                || !WarmupState::neverWarmed($this->warmupState->get())
                // Not in maintenance mode: the sitemap answers 503 and only the home pages would be seeded (stand).
                || $this->maintenanceMode->isOn()
            ) {
                return 0;
            }
            $tried = $this->flagManager->getFlagData(self::FLAG_CODE);
            $tried = is_array($tried) ? $tried : [];
            $at = (int)($tried['at'] ?? 0);
            $tries = max(0, (int)($tried['tries'] ?? 0));
            $now = $this->clock->now();
            if ($tries > 0 && $now - $at < self::pause($tries)) {
                return 0;
            }
            $counts = $this->pageRepository->countByState();
            if (($counts[PageRepository::STATE_READY] ?? 0) > 0 || ($counts[PageRepository::STATE_STALE] ?? 0) > 0) {
                return 0;
            }
            $this->flagManager->saveFlag(self::FLAG_CODE, ['at' => $now, 'tries' => $tries + 1]);
            $added = $this->warmupQueue->seedFromSitemaps();
            if ($added > 0) {
                $this->logger->info(sprintf('Leggerio: first warm-up started with %d pages from the sitemaps.', $added));
            }

            return $added;
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: first warm-up not started: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Pause after the n-th attempt that seeded nothing: 10 minutes, doubled each time, at most a day.
     *
     * @param int $tries
     * @return int Seconds
     */
    public static function pause(int $tries): int // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return (int)min(self::RETRY_MAX, self::RETRY_AFTER * (2 ** min(20, max(0, $tries - 1))));
    }
}
