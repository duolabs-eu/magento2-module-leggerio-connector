<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\View\Deployment\Version;

/**
 * The shop's deployed static content version (pub/static/deployed_version.txt, "assetVersion" of the service API).
 *
 * Read once per process (Magento memoizes it as well). Null when it cannot be read or is not a valid service token
 * ([A-Za-z0-9_.-], at most 64 characters): then copies are not compared by version and the field is not sent.
 */
class StaticVersion
{
    private const PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    /** @var bool */
    private bool $loaded = false;

    /** @var string|null */
    private ?string $value = null;

    /**
     * @param Version $version
     */
    public function __construct(private readonly Version $version)
    {
    }

    /**
     * Deployed static content version, or null when unknown (read once).
     *
     * @return string|null
     */
    public function get(): ?string
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $this->value = self::sanitize($this->read());
        }

        return $this->value;
    }

    /**
     * The static content version when it has the expected form, else null.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function sanitize( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        mixed $value
    ): ?string {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $value = trim((string)$value);

        return preg_match(self::PATTERN, $value) ? $value : null;
    }

    /**
     * Raw static content version from Magento (null when it cannot be read).
     *
     * @return mixed
     */
    private function read(): mixed
    {
        try {
            return $this->version->getValue();
        } catch (\Throwable) {
            return null;
        }
    }
}
