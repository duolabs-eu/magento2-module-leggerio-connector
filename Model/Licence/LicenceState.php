<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Licence;

use DuoLabs\LeggerioConnector\Model\Clock;
use Magento\Framework\FlagManager;

/**
 * The last accepted licence lease, kept in the flag table ("greenlight_licence").
 *
 * Read at most once per process (one flag query per storefront request, no HTTP). The stored lease is checked
 * again (signature, site) when it is loaded, so an edited database row or a changed Service URL does not count.
 *
 * Flag data: {"lease": {site, active, until, issuedAt, sig}, "rejected": {"reason": "...", "at": <unix>}}
 */
class LicenceState
{
    public const FLAG_CODE = 'greenlight_licence';

    /**
     * A newer lease that changes nothing but the dates is written at most this often (seconds); it is still used
     * by the running process at once.
     */
    public const PERSIST_INTERVAL = 300;

    /**
     * @var array{lease: Lease|null, rejected: array{reason: string, at: int}|null}|null
     */
    private ?array $loaded = null;

    /**
     * issuedAt of the lease in the flag table (the in-process lease may be newer).
     *
     * @var int|null
     */
    private ?int $persistedIssuedAt = null;

    /**
     * @param FlagManager $flagManager
     * @param LeaseVerifier $verifier
     * @param Clock $clock
     */
    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly LeaseVerifier $verifier,
        private readonly Clock $clock
    ) {
    }

    /**
     * Stored lease, or null.
     *
     * @return Lease|null
     */
    public function getLease(): ?Lease
    {
        return $this->load()['lease'];
    }

    /**
     * The licence is active: the last accepted lease is active and has not expired.
     *
     * @param int|null $now
     * @return bool
     */
    public function isActive(?int $now = null): bool
    {
        $lease = $this->getLease();

        return $lease !== null && $lease->isActiveAt($now ?? $this->clock->now());
    }

    /**
     * Why the licence is not active, for people; null when it is active.
     *
     * @param int|null $now
     * @return string|null
     */
    public function reason(?int $now = null): ?string
    {
        $now ??= $this->clock->now();
        if ($this->isActive($now)) {
            return null;
        }
        if (!$this->verifier->isSodiumAvailable()) {
            return 'The PHP sodium extension is missing, licence leases cannot be verified.';
        }
        $lease = $this->getLease();
        if ($lease === null) {
            $text = 'No licence lease received from the service yet (it comes with the first successful pull:'
                . ' cron or bin/magento greenlight:run).';
            $rejected = $this->load()['rejected'];
            if ($rejected !== null) {
                $text .= sprintf(
                    ' Last lease rejected at %s: %s.',
                    gmdate('Y-m-d\TH:i:s\Z', $rejected['at']),
                    $rejected['reason']
                );
            }

            return $text;
        }
        if (!$lease->active) {
            return sprintf('Disabled by the service (site paused or account suspended) at %s.', $lease->issuedAt);
        }

        return sprintf(
            'The licence lease expired at %s; last contact with the service at %s (no connection since:'
            . ' check that cron or greenlight:run runs and the service is reachable).',
            $lease->until,
            $lease->issuedAt
        );
    }

    /**
     * Summary for the progress report: {"active": bool, "until": iso|null}.
     *
     * @return array{active: bool, until: string|null}
     */
    public function summary(): array
    {
        $lease = $this->getLease();

        return ['active' => $this->isActive(), 'until' => $lease?->until];
    }

    /**
     * Store a lease that LeaseVerifier accepted.
     *
     * @param Lease $lease
     * @return void
     */
    public function accept(Lease $lease): void
    {
        $state = $this->load();
        $previous = $state['lease'];
        $this->loaded = ['lease' => $lease, 'rejected' => null];
        $mustWrite = $previous === null
            || $state['rejected'] !== null
            || $previous->active !== $lease->active
            || $previous->site !== $lease->site
            || $lease->untilTs < $previous->untilTs
            || $this->persistedIssuedAt === null
            || $lease->issuedAtTs - $this->persistedIssuedAt >= self::PERSIST_INTERVAL;
        if ($mustWrite) {
            $this->flagManager->saveFlag(self::FLAG_CODE, ['lease' => $lease->toArray()]);
            $this->persistedIssuedAt = $lease->issuedAtTs;
        }
    }

    /**
     * Remember why the last received lease was rejected (written only when the reason changes).
     *
     * @param string $reason
     * @return bool The reason is new (it was written)
     */
    public function reject(string $reason): bool
    {
        $state = $this->load();
        if ($state['rejected'] !== null && $state['rejected']['reason'] === $reason) {
            return false;
        }
        $rejected = ['reason' => $reason, 'at' => $this->clock->now()];
        $this->loaded = ['lease' => $state['lease'], 'rejected' => $rejected];
        $data = ['rejected' => $rejected];
        $raw = $this->flagManager->getFlagData(self::FLAG_CODE);
        if (is_array($raw) && is_array($raw['lease'] ?? null)) {
            $data['lease'] = $raw['lease'];
        }
        $this->flagManager->saveFlag(self::FLAG_CODE, $data);

        return true;
    }

    /**
     * Reason and time of the last rejected lease, or null.
     *
     * @return array{reason: string, at: int}|null
     */
    public function lastRejection(): ?array
    {
        return $this->load()['rejected'];
    }

    /**
     * Forget the in-process copy (next call reads the flag again).
     *
     * @return void
     */
    public function reset(): void
    {
        $this->loaded = null;
        $this->persistedIssuedAt = null;
    }

    /**
     * Load the stored lease and last rejection once per request.
     *
     * @return array{lease: Lease|null, rejected: array{reason: string, at: int}|null}
     */
    private function load(): array
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }
        $lease = null;
        $rejected = null;
        try {
            $data = $this->flagManager->getFlagData(self::FLAG_CODE);
        } catch (\Throwable) {
            $data = null;
        }
        if (is_array($data)) {
            $candidate = Lease::fromArray($data['lease'] ?? null);
            if ($candidate !== null && $this->verifier->checkAuthentic($candidate) === null) {
                $lease = $candidate;
                $this->persistedIssuedAt = $candidate->issuedAtTs;
            }
            $raw = $data['rejected'] ?? null;
            if (is_array($raw) && is_string($raw['reason'] ?? null)) {
                $rejected = ['reason' => $raw['reason'], 'at' => (int)($raw['at'] ?? 0)];
            }
        }

        return $this->loaded = ['lease' => $lease, 'rejected' => $rejected];
    }
}
