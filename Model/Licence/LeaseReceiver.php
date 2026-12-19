<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Licence;

use DuoLabs\LeggerioConnector\Model\Clock;
use Psr\Log\LoggerInterface;

/**
 * The one place where a lease received from the service is verified and stored (called by ApiClient for every
 * response body, successful or not). Never throws.
 */
class LeaseReceiver
{
    /**
     * @param LeaseVerifier $verifier
     * @param LicenceState $licenceState
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly LeaseVerifier $verifier,
        private readonly LicenceState $licenceState,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Verify a lease from the service and store it when valid; rejections are logged once per reason.
     *
     * @param mixed $raw The "lease" field of a response
     * @return bool Accepted
     */
    public function receive(mixed $raw): bool
    {
        try {
            $result = $this->verifier->verify($raw, $this->licenceState->getLease(), $this->clock->now());
            if ($result instanceof Lease) {
                $this->licenceState->accept($result);

                return true;
            }
            // A replayed (older) lease is expected now and then (parallel requests); not worth a warning.
            // Logged once per new reason (the same lease arrives with every response).
            if ($result !== LeaseVerifier::REJECT_REPLAY && $this->licenceState->reject($result)) {
                $this->logger->warning('Leggerio: licence lease rejected: ' . $result);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: cannot process the licence lease: ' . $e->getMessage());
        }

        return false;
    }
}
