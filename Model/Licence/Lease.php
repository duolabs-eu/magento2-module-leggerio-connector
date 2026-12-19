<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Licence;

/**
 * A licence lease as sent by the service ("lease" field of every API response).
 *
 * {"site": "...", "active": true, "until": "2026-11-25T18:00:00Z", "issuedAt": "2026-11-22T18:00:00Z", "sig": "<b64>"}
 *
 * The value object only checks the structure (types, ISO-8601 UTC dates); the signature and the site are checked
 * by LeaseVerifier.
 */
class Lease
{
    public const SIGNED_PREFIX = 'gl-lease-v1';

    /**
     * Strict ISO-8601 UTC: 2026-11-25T18:00:00Z, optionally with fractional seconds (2026-11-25T18:00:00.000Z).
     */
    private const DATE_PATTERN = '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?Z$/';

    /**
     * @param string $site
     * @param bool $active
     * @param string $until As received (the signature covers this exact text)
     * @param string $issuedAt As received
     * @param string $sig Base64 Ed25519 signature
     * @param int $untilTs
     * @param int $issuedAtTs
     */
    private function __construct(
        public readonly string $site,
        public readonly bool $active,
        public readonly string $until,
        public readonly string $issuedAt,
        public readonly string $sig,
        public readonly int $untilTs,
        public readonly int $issuedAtTs
    ) {
    }

    /**
     * Build a lease from decoded JSON; null when a field is missing or has the wrong type.
     *
     * @param mixed $data Decoded "lease" object
     * @return self|null Null when a field is missing, has the wrong type or a date is not ISO-8601 UTC
     */
    public static function fromArray( // phpcs:ignore Magento2.Functions.StaticFunction -- named constructor
        mixed $data
    ): ?self {
        if (!is_array($data)) {
            return null;
        }
        $site = $data['site'] ?? null;
        $active = $data['active'] ?? null;
        $until = $data['until'] ?? null;
        $issuedAt = $data['issuedAt'] ?? null;
        $sig = $data['sig'] ?? null;
        if (!is_string($site) || $site === '' || !is_bool($active) || !is_string($until)
            || !is_string($issuedAt) || !is_string($sig) || $sig === ''
            || preg_match('/[\r\n]/', $site)
        ) {
            return null;
        }
        $untilTs = self::parseDate($until);
        $issuedAtTs = self::parseDate($issuedAt);
        if ($untilTs === null || $issuedAtTs === null) {
            return null;
        }

        return new self($site, $active, $until, $issuedAt, $sig, $untilTs, $issuedAtTs);
    }

    /**
     * Unix time of a strict ISO-8601 UTC date, or null.
     *
     * @param string $value
     * @return int|null
     */
    public static function parseDate( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $value
    ): ?int {
        if (!preg_match(self::DATE_PATTERN, $value, $matches)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $matches[1], new \DateTimeZone('UTC'));
        // Rejects overflowing values such as 2026-02-30 or 25:00:00, which PHP would silently roll over.
        if ($date === false || $date->format('Y-m-d\TH:i:s') !== $matches[1]) {
            return null;
        }

        return $date->getTimestamp();
    }

    /**
     * The exact string the service signs.
     *
     * @return string
     */
    public function signedMessage(): string
    {
        return implode("\n", [
            self::SIGNED_PREFIX,
            $this->site,
            $this->active ? '1' : '0',
            $this->until,
            $this->issuedAt,
        ]);
    }

    /**
     * Active and not expired.
     *
     * @param int $now
     * @return bool
     */
    public function isActiveAt(int $now): bool
    {
        return $this->active && $this->untilTs > $now;
    }

    /**
     * Same shape as received (for storage).
     *
     * @return array{site: string, active: bool, until: string, issuedAt: string, sig: string}
     */
    public function toArray(): array
    {
        return [
            'site' => $this->site,
            'active' => $this->active,
            'until' => $this->until,
            'issuedAt' => $this->issuedAt,
            'sig' => $this->sig,
        ];
    }
}
