<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * A page URL as it may be written to a log: without its query and fragment (search terms, filters and other values
 * a visitor typed stay out of the logs); "?…" marks that the URL had a query.
 */
class LogUrl
{
    /**
     * URL without query and fragment.
     *
     * @param string|null $url
     * @return string
     */
    public static function strip( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        ?string $url
    ): string {
        $url = (string)$url;
        $cut = strcspn($url, '?#');
        if ($cut === strlen($url)) {
            return $url;
        }

        return substr($url, 0, $cut) . ($url[$cut] === '?' ? '?…' : '');
    }
}
