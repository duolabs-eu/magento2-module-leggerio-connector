<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Mobile / desktop by User-Agent. The rule must stay identical to the one of the Greenlight service.
 */
class DeviceDetector
{
    public const MOBILE = 'mobile';
    public const DESKTOP = 'desktop';
    public const DEVICES = [self::MOBILE, self::DESKTOP];
    public const REGEX = 'Mobi|Android.+Mobile|iPhone|iPod|Windows Phone|Opera Mini|IEMobile';
    public const PATTERN = '/' . self::REGEX . '/i';

    /**
     * Device of a user agent: mobile or desktop (desktop when unknown).
     *
     * @param string|null $userAgent
     * @return string
     */
    public function detect(?string $userAgent): string
    {
        if ($userAgent === null || $userAgent === '') {
            return self::DESKTOP;
        }

        return preg_match(self::PATTERN, $userAgent) ? self::MOBILE : self::DESKTOP;
    }

    /**
     * Normalized device name or null when the value is not a known device.
     *
     * @param mixed $value
     * @return string|null
     */
    public function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return in_array($value, self::DEVICES, true) ? $value : null;
    }
}
