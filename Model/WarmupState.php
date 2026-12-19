<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\FlagManager;

/**
 * Progress of the current warm-up run (flag table): {active, startedAt, total, done}.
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
     * @return array{active: bool, startedAt: string|null, total: int, done: int}
     */
    public function get(): array
    {
        $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        $data = is_array($data) ? $data : [];

        return [
            'active' => (bool)($data['active'] ?? false),
            'startedAt' => is_string($data['startedAt'] ?? null) ? $data['startedAt'] : null,
            'total' => max(0, (int)($data['total'] ?? 0)),
            'done' => max(0, (int)($data['done'] ?? 0)),
        ];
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
        if ($state['active']) {
            $state['total'] += max(0, $pages);
        } else {
            $state = [
                'active' => true,
                'startedAt' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()),
                'total' => max(0, $pages),
                'done' => 0,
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
}
