<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\FlagManager;

/**
 * Progress of the current warm-up run (flag table): {active, startedAt, total, done, errors, lastError}.
 *
 * 0.9.0: errors counts the pages of the current (or last) run whose request did not give the page (any status but
 * 200, 404 and 410, network errors included), lastError is the last of them: {status (0 = no answer), path (without
 * host and query), at (UTC), by ("cloudflare" when the answer came from Cloudflare, else null)}. Both start again
 * with a new run. Sent in the progress report; the panel shows why a shop refuses the warm-up (site 11: Cloudflare
 * 403).
 */
class WarmupState
{
    public const FLAG_CODE = 'greenlight_warmup';

    /**
     * @param FlagManager $flagManager
     * @param Clock $clock
     */
    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly Clock $clock
    ) {
    }

    /**
     * Warm-up progress: active, start time, total and done.
     *
     * "first" (0.9.1): this is the shop's first warm-up (nothing was warmed before); the warmer may go faster.
     *
     * @return array{active: bool, startedAt: string|null, total: int, done: int, errors: int, first: bool,
     *     lastError: array{status: int, path: string, at: string, by: string|null}|null}
     */
    public function get(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        $data = is_array($data) ? $data : [];
        $last = is_array($data['lastError'] ?? null) ? $data['lastError'] : null;

        return [
            'active' => (bool)($data['active'] ?? false),
            'startedAt' => is_string($data['startedAt'] ?? null) ? $data['startedAt'] : null,
            'total' => max(0, (int)($data['total'] ?? 0)),
            'done' => max(0, (int)($data['done'] ?? 0)),
            'errors' => max(0, (int)($data['errors'] ?? 0)),
            'first' => (bool)($data['first'] ?? false),
            'lastError' => $last !== null ? [
                'status' => (int)($last['status'] ?? 0),
                'path' => (string)($last['path'] ?? ''),
                'at' => (string)($last['at'] ?? ''),
                'by' => is_string($last['by'] ?? null) ? $last['by'] : null,
            ] : null,
        ];
    }

    /**
     * Count a page whose warm-up request did not give the page and keep it as the last error.
     *
     * @param int $status HTTP status, 0 = no answer
     * @param string $url
     * @param string|null $by "cloudflare" or null
     * @return void
     */
    public function recordError(int $status, string $url, ?string $by): void
    {
        $state = $this->get();
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- string parsing only
        $path = (string)parse_url($url, PHP_URL_PATH);
        $state['errors']++;
        $state['lastError'] = [
            'status' => max(0, $status),
            'path' => $path !== '' ? substr($path, 0, 512) : '/',
            'at' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
            'by' => $by,
        ];
        $this->flagManager->saveFlag(self::FLAG_CODE, $state);
    }

    /**
     * Start a run, or add pages to the running one.
     *
     * @param int $pages
     * @return void
     */
    public function start(int $pages): void
    {
        $state = $this->get();
        if (!$state['active'] && $pages <= 0) {
            // Nothing to warm (e.g. a full cache flush on a shop without pages): no empty warm-up, so a new shop keeps
            // "no warm-up yet" and its first warm-up still starts by itself (stand 20.12, 0.9.1).
            return;
        }
        if ($state['active']) {
            $state['total'] += max(0, $pages);
        } else {
            $state = [
                'active' => true,
                'startedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
                'total' => max(0, $pages),
                'done' => 0,
                'errors' => 0,
                // No warm-up with pages before: the shop's first one (0.9.1; an empty "0 of 0" does not count).
                'first' => self::neverWarmed($state),
                'lastError' => null,
            ];
        }
        $this->flagManager->saveFlag(self::FLAG_CODE, $state);
    }

    /**
     * Count pages done in the running warm-up.
     *
     * @param int $pages
     * @return void
     */
    public function advance(int $pages): void
    {
        $state = $this->get();
        if (!$state['active'] || $pages <= 0) {
            return;
        }
        $state['done'] = min($state['total'], $state['done'] + $pages);
        $this->flagManager->saveFlag(self::FLAG_CODE, $state);
    }

    /**
     * Mark the running warm-up finished.
     *
     * @return void
     */
    public function finish(): void
    {
        $state = $this->get();
        if (!$state['active']) {
            return;
        }
        $state['active'] = false;
        $state['done'] = $state['total'];
        $this->flagManager->saveFlag(self::FLAG_CODE, $state);
    }

    /**
     * Whether the shop never had a warm-up with pages (0.9.1): no start, or only an empty one ("0 of 0", written by a
     * cache flush on a shop without pages before the fix).
     *
     * @param array{startedAt: string|null, total: int, done: int} $state get()
     * @return bool
     */
    public static function neverWarmed(array $state): bool // phpcs:ignore Magento2.Functions.StaticFunction
    {
        return $state['startedAt'] === null || ($state['total'] === 0 && $state['done'] === 0);
    }
}
