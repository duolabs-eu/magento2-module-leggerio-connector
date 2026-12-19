<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\DeploymentConfig;

/**
 * Keyed hash of a visitor's client key (ClientAddress: IPv4 address or IPv6 /64) for the rate counters
 * (greenlight_rate, greenlight_verify_rate) and log lines: HMAC-SHA256 with the shop's crypt key from app/etc/env.php.
 * A plain hash of an IPv4 address can be reversed by trying all 2^32 addresses; without the shop's key it cannot.
 * The key is never stored or logged; a changed key only starts the per-minute counters afresh. Magento cannot run
 * without crypt/key; should it be unreadable, the hash is still computed (unkeyed) so the rate limits keep working.
 */
class ClientHasher
{
    private const CONTEXT = 'leggerio-client|';

    private ?string $secret = null;

    /**
     * @param DeploymentConfig $deploymentConfig
     */
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    /**
     * HMAC-SHA256 (64 hex characters) of the client key, case and surrounding spaces ignored.
     *
     * @param string $clientKey
     * @return string
     */
    public function hash(string $clientKey): string
    {
        return hash_hmac('sha256', self::CONTEXT . strtolower(trim($clientKey)), $this->secret());
    }

    /**
     * The shop's crypt key (all keys of crypt/key, as stored); empty when it cannot be read.
     *
     * @return string
     */
    private function secret(): string
    {
        if ($this->secret === null) {
            try {
                $this->secret = (string)$this->deploymentConfig->get('crypt/key');
            } catch (\Throwable) {
                $this->secret = '';
            }
        }

        return $this->secret;
    }
}
