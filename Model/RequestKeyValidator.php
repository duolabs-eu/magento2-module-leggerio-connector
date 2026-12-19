<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Request\Http as HttpRequest;

/**
 * Checks that a request carries the configured Greenlight API key in the x-gl-key header.
 */
class RequestKeyValidator
{
    public const HEADER = 'x-gl-key';

    /**
     * @param Config $config
     */
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Whether the request carries the configured API key (module enabled, constant-time comparison).
     *
     * @param HttpRequest $request
     * @return bool
     */
    public function isValid(HttpRequest $request): bool
    {
        try {
            if (!$this->config->isEnabled()) {
                return false;
            }
            $expected = $this->config->getApiKey();
            if ($expected === '') {
                return false;
            }
            $provided = $request->getHeader(self::HEADER);
            if (!is_string($provided) || $provided === '') {
                return false;
            }

            return hash_equals($expected, $provided);
        } catch (\Throwable) {
            return false;
        }
    }
}
