<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Licence;

use DuoLabs\LeggerioConnector\Model\Config;

/**
 * Checks a licence lease received from the service:
 * - Ed25519 signature over "gl-lease-v1\n<site>\n<1|0>\n<until>\n<issuedAt>" with the embedded public key;
 * - "site" equals host[:port] of the configured Service URL (case-insensitive);
 * - issuedAt at most 10 minutes in the future and not older than the stored lease's issuedAt (no replay);
 * - dates are ISO-8601 UTC.
 *
 * Without the sodium extension every lease is invalid.
 */
class LeaseVerifier
{
    /**
     * Public key of the Greenlight service (Ed25519, hex). Wired in etc/di.xml as the "publicKeyHex" argument.
     */
    public const PUBLIC_KEY = '64527d0d265abce84c84c82ef50756028cc97f0dd4bd756a584a198b310e9572';
    public const MAX_FUTURE_SKEW = 600;

    public const REJECT_NO_SODIUM = 'the PHP sodium extension is missing';
    public const REJECT_MALFORMED = 'malformed lease';
    public const REJECT_SIGNATURE = 'invalid signature';
    public const REJECT_SITE = 'site does not match the Service URL';
    public const REJECT_FUTURE = 'issuedAt is in the future';
    public const REJECT_REPLAY = 'older than the stored lease';
    public const REJECT_KEY = 'invalid public key';

    /**
     * @param Config $config
     * @param string $publicKeyHex Ed25519 public key, 64 hex characters (production: self::PUBLIC_KEY via di.xml)
     */
    public function __construct(
        private readonly Config $config,
        private readonly string $publicKeyHex
    ) {
    }

    /**
     * Whether the sodium extension can verify signatures.
     *
     * @return bool
     */
    public function isSodiumAvailable(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /**
     * Full check of a lease received now.
     *
     * @param mixed $raw Decoded "lease" field
     * @param Lease|null $stored The last accepted lease
     * @param int $now
     * @return Lease|string The accepted lease or the rejection reason
     */
    public function verify(mixed $raw, ?Lease $stored, int $now): Lease|string
    {
        $lease = Lease::fromArray($raw);
        if ($lease === null) {
            return self::REJECT_MALFORMED;
        }
        $error = $this->checkAuthentic($lease);
        if ($error !== null) {
            return $error;
        }
        if ($lease->issuedAtTs > $now + self::MAX_FUTURE_SKEW) {
            return self::REJECT_FUTURE;
        }
        if ($stored !== null && $lease->issuedAtTs < $stored->issuedAtTs) {
            return self::REJECT_REPLAY;
        }

        return $lease;
    }

    /**
     * Signature and site only (used again when a stored lease is loaded from the database).
     *
     * @param Lease $lease
     * @return string|null Rejection reason, null when authentic
     */
    public function checkAuthentic(Lease $lease): ?string
    {
        if (!$this->isSodiumAvailable()) {
            return self::REJECT_NO_SODIUM;
        }
        $key = $this->publicKey();
        if ($key === null) {
            return self::REJECT_KEY;
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- strict decode of the licence lease signature
        $sig = base64_decode($lease->sig, true);
        if (!is_string($sig) || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return self::REJECT_SIGNATURE;
        }
        try {
            if (!sodium_crypto_sign_verify_detached($sig, $lease->signedMessage(), $key)) {
                return self::REJECT_SIGNATURE;
            }
        } catch (\Throwable) {
            return self::REJECT_SIGNATURE;
        }
        $expected = $this->config->getServiceHost();
        if ($expected === '' || strtolower(trim($lease->site)) !== $expected) {
            return self::REJECT_SITE;
        }

        return null;
    }

    /**
     * Binary Ed25519 public key, or null when the configured hex key is not valid.
     *
     * @return string|null
     */
    private function publicKey(): ?string
    {
        $hex = strtolower(trim($this->publicKeyHex));
        if (!preg_match('/^[0-9a-f]{64}$/', $hex)) {
            return null;
        }
        $key = hex2bin($hex);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
    }
}
