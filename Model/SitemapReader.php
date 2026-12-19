<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Psr\Log\LoggerInterface;

/**
 * Page URLs of a sitemap (urlset, or a sitemapindex one level deep), fetched over HTTP from the shop.
 */
class SitemapReader
{
    public const MAX_URLS = 50000;
    public const MAX_CHILD_SITEMAPS = 50;

    /**
     * @param PageFetcher $pageFetcher
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageFetcher $pageFetcher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Page URLs of a sitemap, child sitemaps of a sitemap index included.
     *
     * @param string $sitemapUrl
     * @return string[]
     */
    public function read(string $sitemapUrl): array
    {
        $urls = [];
        $this->collect($sitemapUrl, $urls, true);

        return array_keys($urls);
    }

    /**
     * Parse one sitemap document.
     *
     * @param string $xml
     * @return array{index: bool, locations: string[]}
     */
    public function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($document === false) {
            return ['index' => false, 'locations' => []];
        }
        $locations = [];
        foreach ($document->xpath('//*[local-name()="loc"]') ?: [] as $loc) {
            $value = trim((string)$loc);
            if (preg_match('#^https?://#i', $value)) {
                $locations[] = $value;
            }
        }

        return ['index' => strtolower($document->getName()) === 'sitemapindex', 'locations' => $locations];
    }

    /**
     * Add the URLs of a sitemap to the list, following a sitemap index one level deep.
     *
     * @param string $sitemapUrl
     * @param array<string,true> $urls
     * @param bool $followIndex
     * @return void
     */
    private function collect(string $sitemapUrl, array &$urls, bool $followIndex): void
    {
        $xml = $this->pageFetcher->fetchBody($sitemapUrl);
        if ($xml === null || $xml === '') {
            $this->logger->warning('Leggerio: cannot read sitemap ' . LogUrl::strip($sitemapUrl));

            return;
        }
        $parsed = $this->parse($xml);
        if ($parsed['index']) {
            if ($followIndex) {
                foreach (array_slice($parsed['locations'], 0, self::MAX_CHILD_SITEMAPS) as $child) {
                    $this->collect($child, $urls, false);
                }
            }

            return;
        }
        foreach ($parsed['locations'] as $location) {
            if (count($urls) >= self::MAX_URLS) {
                return;
            }
            $urls[$location] = true;
        }
    }
}
