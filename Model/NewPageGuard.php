<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\PageCache\Identifier;
use Psr\Log\LoggerInterface;

/**
 * Keeps visitors from creating page rows and optimization jobs at will.
 *
 * 1. Marketing parameters (utm_*, gclid, fbclid, ...: Magento's own list, getMarketingPatterns()) are removed from
 *    the URL first. The URL recorded and sent to the service is the clean one: a campaign landing is optimized like
 *    the page itself, and no tracking value is stored.
 *    The page cache identifier (the row's ref) stays what Magento computes for the request, and Magento does not
 *    treat these parameters alike on every version (checked against the vendor code): 2.4.8 hashes the URL string
 *    with the parameters cut out, so ?p=2&utm_source=x shares the entry of ?p=2, but ?utm_source=x alone keeps a
 *    trailing "?" and is an entry of its own; 2.4.9 cuts them from the path part only and hashes the full query
 *    array, so every campaign URL is an entry of its own; the shipped Varnish VCL removes them before the request
 *    reaches Magento. Where the ref is not the clean page's, the row gets a copy of its own (served to the same
 *    campaign URL); the warm-up of its clean URL answers with another ref and marks the row not warmable
 *    (Warmer::apply()). Such rows are new pages and count against the limit (3).
 * 2. Query allow-list: every distinct query string is its own page cache entry and URL. Only a URL whose remaining
 *    query consists of significant parameters (Config::getQueryParams(): pagination, sorting, layered navigation
 *    filters; search only when the shop lists q) is recorded and submitted; with any other parameter (?x=1) the
 *    visitor gets the original page and nothing is stored. Names are compared exactly as they stand in the URL: the only
 *    normalisation is a trailing "[]" (color[]=4 is "color"); P=2, %70=2 (encoded "p"), color[x]=4 and
 *    color%5B%5D=4 are not significant. The values of allowed parameters are free; the number of query variants
 *    per path is capped instead (Config::getVariantsPerPath(), PageSubmitter: variant-limit).
 * 3. Rate limit: at most Config::getNewPagesPerMinute() pages not seen before per store view and minute. Counted
 *    with an atomic database counter (RateCounter, table greenlight_rate: one row per store and minute), so
 *    concurrent requests never read the same count; the counter is only touched when a page never seen before is
 *    about to be recorded. Pages already known and the module's own warm-up requests are never limited
 *    (PageSubmitter::handle()).
 * 4. Per-client share: of that budget one visitor (ClientAddress: IP address, IPv6 per /64; its row holds only a
 *    keyed hash of it, ClientHasher) may use at
 *    most Config::getNewPagesPerClient() per store view and minute, so one client cannot use up the store's budget
 *    and keep every other visitor's new pages out. Checked before the store's count: a refused client does not
 *    use up the store's budget. Not counted when the address is unknown, nor while the store's budget of the
 *    minute is used up (read first, RateCounter::current()): the request is refused by the store's limit anyway,
 *    and no per-client row is written, so the table does not record the request rate of every client.
 */
class NewPageGuard
{
    private const STORE_BUCKET_PREFIX = 's:';
    private const CLIENT_BUCKET_PREFIX = 'c:';
    private const WINDOW = 60;
    /** Counter rows of minutes older than this many minutes are removed by the cleanup cron (purgeOldWindows()). */
    private const KEEP_WINDOWS = 2;

    /**
     * Copy of Magento\Framework\App\PageCache\Identifier::getMarketingParameterPatterns() (identical in 2.4.8 and
     * 2.4.9); used only where Magento has no such method (before 2.4.7).
     */
    public const MARKETING_PARAMETER_PATTERNS = [
        '/&?gad_source\=[^&]+/',
        '/&?gbraid\=[^&]+/',
        '/&?wbraid\=[^&]+/',
        '/&?_gl\=[^&]+/',
        '/&?dclid\=[^&]+/',
        '/&?gclsrc\=[^&]+/',
        '/&?srsltid\=[^&]+/',
        '/&?msclkid\=[^&]+/',
        '/&?_kx\=[^&]+/',
        '/&?gclid\=[^&]+/',
        '/&?cx\=[^&]+/',
        '/&?ie\=[^&]+/',
        '/&?cof\=[^&]+/',
        '/&?siteurl\=[^&]+/',
        '/&?zanpid\=[^&]+/',
        '/&?origin\=[^&]+/',
        '/&?fbclid\=[^&]+/',
        '/&?mc_(.*?)\=[^&]+/',
        '/&?utm_(.*?)\=[^&]+/',
        '/&?_bta_(.*?)\=[^&]+/',
    ];

    /**
     * @var string[]|null
     */
    private ?array $marketingPatterns = null;

    /**
     * @param Config $config
     * @param RateCounter $rateCounter
     * @param Clock $clock
     * @param LoggerInterface $logger
     * @param Identifier $identifier Magento's page cache identifier: only its marketing parameter list is used
     * @param ClientAddress $clientAddress
     * @param ClientHasher $clientHasher
     */
    public function __construct(
        private readonly Config $config,
        private readonly RateCounter $rateCounter,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly Identifier $identifier,
        private readonly ClientAddress $clientAddress,
        private readonly ClientHasher $clientHasher
    ) {
    }

    /**
     * URL to record and submit: without marketing parameters, null when an insignificant parameter remains.
     *
     * The URL to record and submit: the URL without marketing parameters, or null when what remains of the query
     * has a parameter that is not significant (the page is not recorded).
     *
     * @param string $url
     * @return string|null
     */
    public function significantUrl(string $url): ?string
    {
        $url = $this->stripMarketingParams($url);

        return $this->hasSignificantQueryOnly($url) ? $url : null;
    }

    /**
     * Remove the parameters Magento treats as marketing parameters. A name=value pair is removed when one of
     * Magento's patterns matches it from its first character (size=L is not taken for ie=L). Without any such
     * parameter the URL is returned unchanged; when no other parameter is left, the "?" goes too.
     *
     * @param string $url
     * @return string
     */
    public function stripMarketingParams(string $url): string
    {
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $start = strpos($url, '?');
        if ($start === false) {
            return $url . $fragment;
        }
        $kept = [];
        $removed = false;
        foreach (explode('&', substr($url, $start + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }
            if ($this->isMarketingPair($pair)) {
                $removed = true;
                continue;
            }
            $kept[] = $pair;
        }
        if (!$removed) {
            return $url . $fragment;
        }

        return substr($url, 0, $start) . ($kept !== [] ? '?' . implode('&', $kept) : '') . $fragment;
    }

    /**
     * Whether the URL has no query or only significant query parameters.
     *
     * True when the URL has no query or only significant query parameters. Marketing parameters are not
     * significant: significantUrl() removes them first.
     *
     * @param string $url
     * @return bool
     */
    public function hasSignificantQueryOnly(string $url): bool
    {
        $fragment = strpos($url, '#');
        if ($fragment !== false) {
            $url = substr($url, 0, $fragment);
        }
        $start = strpos($url, '?');
        if ($start === false) {
            return true;
        }
        $query = substr($url, $start + 1);
        if ($query === '') {
            return true;
        }
        $allowed = array_flip($this->config->getQueryParams());
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            if (!isset($allowed[self::parameterName(explode('=', $pair, 2)[0])])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The name an allow-list entry must equal: the raw name as it stands in the URL, a trailing "[]" removed
     * (color[]=1). Nothing else is normalised: no case folding, no URL decoding, no other bracket form.
     *
     * @param string $rawName
     * @return string
     */
    public static function parameterName( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $rawName
    ): string {
        return str_ends_with($rawName, '[]') ? substr($rawName, 0, -2) : $rawName;
    }

    /**
     * Magento's marketing parameter patterns, else the module's copy of them.
     *
     * Magento's marketing parameter patterns (Identifier::getMarketingParameterPatterns(), 2.4.7+, including
     * what plugins or a preference add), else the copy in MARKETING_PARAMETER_PATTERNS.
     *
     * @return string[]
     */
    public function getMarketingPatterns(): array
    {
        if ($this->marketingPatterns === null) {
            $patterns = [];
            try {
                if (method_exists($this->identifier, 'getMarketingParameterPatterns')) {
                    foreach ((array)$this->identifier->getMarketingParameterPatterns() as $pattern) {
                        if (is_string($pattern) && $this->isValidPattern($pattern)) {
                            $patterns[] = $pattern;
                        }
                    }
                }
            } catch (\Throwable) {
                $patterns = [];
            }
            $this->marketingPatterns = $patterns !== [] ? $patterns : self::MARKETING_PARAMETER_PATTERNS;
        }

        return $this->marketingPatterns;
    }

    /**
     * Whether a query pair starts with a marketing parameter.
     *
     * @param string $pair name=value as in the URL
     * @return bool
     */
    private function isMarketingPair(string $pair): bool
    {
        foreach ($this->getMarketingPatterns() as $pattern) {
            if (preg_match($pattern, $pair, $match, PREG_OFFSET_CAPTURE) === 1 && $match[0][1] === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count one new page for the client and the store; false when this minute's limit is reached.
     *
     * Count one new page for the current client and the store; false when the client's share or the store's limit
     * of this minute is reached (the store's limit is logged once per minute, a client's only at debug level).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function allowNewPage(?int $storeId): bool
    {
        $minute = intdiv($this->clock->now(), self::WINDOW);
        $limit = $this->config->getNewPagesPerMinute();
        $storeBucket = self::STORE_BUCKET_PREFIX . (int)$storeId;
        $perClient = $this->config->getNewPagesPerClient();
        if ($perClient > 0 && !($limit > 0 && $this->current($storeBucket, $minute) >= $limit)) {
            $client = $this->clientAddress->key();
            if ($client !== null) {
                // Keyed hash (no address in the table), 40 of its hex characters: the bucket column holds 64.
                $hashed = substr($this->clientHasher->hash($client), 0, 40);
                $bucket = self::CLIENT_BUCKET_PREFIX . (int)$storeId . ':' . $hashed;
                $count = $this->count($bucket, $minute);
                if ($count > $perClient) {
                    if ($count === $perClient + 1) {
                        $this->logger->debug(sprintf(
                            'Leggerio: client %s reached %d new pages in one minute for store %d.',
                            substr($hashed, 0, 12),
                            $perClient,
                            (int)$storeId
                        ));
                    }

                    return false;
                }
            }
        }
        if ($limit <= 0) {
            return true;
        }
        $count = $this->count($storeBucket, $minute);
        if ($count <= $limit) {
            return true;
        }
        if ($count === $limit + 1) {
            $this->logger->warning(sprintf(
                'Leggerio: more than %d new pages in one minute for store %d; further new URLs are not recorded'
                . ' or optimized until the next minute (Stores > Configuration > Leggerio > New Pages per Minute).',
                $limit,
                (int)$storeId
            ));
        }

        return false;
    }

    /**
     * Raise the counter of the bucket in this minute and return the new value (0 when the write fails).
     *
     * Raise the counter of $bucket in this minute by one and return the new value; 0 (allowed) when the database
     * write fails (logged).
     *
     * @param string $bucket
     * @param int $minute
     * @return int
     */
    private function count(string $bucket, int $minute): int
    {
        try {
            return $this->rateCounter->increment($bucket, $minute);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: new-page counter failed: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * The counter of $bucket in this minute without raising it; 0 (not used up) when the read fails (logged).
     *
     * @param string $bucket
     * @param int $minute
     * @return int
     */
    private function current(string $bucket, int $minute): int
    {
        try {
            return $this->rateCounter->current($bucket, $minute);
        } catch (\Throwable $e) {
            $this->logger->warning('Leggerio: new-page counter failed: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Remove counter rows of past minutes (cron greenlight_pages_clean).
     *
     * @return int Rows removed
     */
    public function purgeOldWindows(): int
    {
        return $this->rateCounter->purgeBefore(intdiv($this->clock->now(), self::WINDOW) - self::KEEP_WINDOWS);
    }

    /**
     * Whether a regular expression compiles; a broken pattern of another module raises no PHP warning.
     *
     * @param string $pattern
     */
    private function isValidPattern(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}
