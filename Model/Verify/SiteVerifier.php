<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Verify;

use DuoLabs\LeggerioConnector\Model\Config;

/**
 * Answers the trial verification challenge of the Greenlight panel (GET /greenlight/verify?c=<64 hex>).
 *
 * Signed answer: {"v":1,"sig":"<hex>"} with
 * sig = lower-hex(HMAC-SHA256(API key, "leggerio-verify-v1|<service host>|<host>|<c>")).
 *
 * An exceeded rate limit (per client or in all) gives the "limited" answer (429 with Retry-After), whatever else is
 * wrong with the request. Everything else (module off, no key or Service URL, wrong method, query or host, a host or
 * path that is not one of the shop's base URLs, errors, including a rate limiter error) gives the same "invalid" answer
 * (null / 404). Every call does the same work: the rate limit, the configuration reads and exactly one HMAC (over a
 * dummy key and message when the request is not signed), so the invalid answer does not come back noticeably faster
 * than a signature and does not tell whether the module is configured.
 */
class SiteVerifier
{
    public const PREFIX = 'leggerio-verify-v1';
    public const VERSION = 1;
    private const QUERY_PATTERN = '/^c=[0-9a-f]{64}$/D';
    // Same length as a real key (48 bytes), but deliberately not shaped like one, so secret scanners do not flag it.
    private const DUMMY_KEY = 'verify-refusal-dummy-key-not-a-secret-0000000000';

    /**
     * @param Config $config
     * @param RateLimiter $rateLimiter
     */
    public function __construct(
        private readonly Config $config,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    /**
     * Answer body of the verify route, or null for the invalid answer.
     *
     * @param string $method HTTP method
     * @param string $queryString Raw query string (repeated or extra parameters must stay visible)
     * @param string $httpHost Host header as received by the web server
     * @param string $clientKey Rate-limit key of the client (ClientAddress key)
     * @param bool $siteAllowed False when the path or the host is not one of the shop's base URLs (RoutePaths): the
     *     invalid answer, after the same work (rate limit, configuration reads, one HMAC with the dummy key)
     * @return string|null JSON body of the signed answer, null for the invalid answer (or rate limit exceeded)
     */
    public function respond(
        string $method,
        string $queryString,
        string $httpHost,
        string $clientKey,
        bool $siteAllowed = true
    ): ?string {
        return $this->verify($method, $queryString, $httpHost, $clientKey, $siteAllowed)->body;
    }

    /**
     * Like respond(), but tells an exceeded rate limit apart: LIMITED (answered 429 with Retry-After) whenever the
     * limit is exceeded, whatever else is wrong with the request (the limit is checked first and counts every
     * request); a rate limiter error is INVALID (the uniform 404), never LIMITED. The work is the same in every case.
     *
     * @param string $method
     * @param string $queryString
     * @param string $httpHost
     * @param string $clientKey
     * @param bool $siteAllowed
     * @param RateDecision|null $rate The caller's own RateLimiter::check() of this request (VerifyRoutePlugin checks
     *     the limit before it reads the shop's hosts and paths); null: checked here. Never counted twice.
     * @return VerifyResult
     */
    public function verify(
        string $method,
        string $queryString,
        string $httpHost,
        string $clientKey,
        bool $siteAllowed = true,
        ?RateDecision $rate = null
    ): VerifyResult {
        $rate ??= $this->rateLimiter->check($clientKey);
        $allowed = $rate->isAllowed();
        $valid = $method === 'GET' && preg_match(self::QUERY_PATTERN, $queryString) === 1;
        $challenge = $valid ? substr($queryString, 2) : str_repeat('0', 64);
        $host = self::normalizeHost($httpHost);

        try {
            $enabled = $this->config->isEnabled();
            $key = $this->config->getApiKey();
            $serviceHost = $this->config->getServiceHost();
        } catch (\Throwable) {
            $enabled = false;
            $key = '';
            $serviceHost = '';
        }

        $sign = $allowed && $siteAllowed && $valid && $enabled && $key !== '' && $serviceHost !== '' && $host !== '';
        $sig = hash_hmac(
            'sha256',
            self::message(
                $serviceHost !== '' ? $serviceHost : 'invalid.invalid',
                $host !== '' ? $host : 'invalid.invalid',
                $challenge
            ),
            $sign ? $key : self::DUMMY_KEY
        );
        if ($rate->isLimited()) {
            return VerifyResult::limited($rate->retryAfter);
        }
        if (!$sign) {
            return VerifyResult::invalid();
        }

        return VerifyResult::signed('{"v":' . self::VERSION . ',"sig":"' . $sig . '"}');
    }

    /**
     * The signed string.
     *
     * @param string $serviceHost
     * @param string $host
     * @param string $challenge
     * @return string
     */
    public static function message( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $serviceHost,
        string $host,
        string $challenge
    ): string {
        return self::PREFIX . '|' . $serviceHost . '|' . $host . '|' . $challenge;
    }

    /**
     * Normalize the request host; empty string when it is not a valid host.
     *
     * Request host: lower case, without the port and without a trailing dot; empty string when it is not a valid
     * host name, IPv4 or bracketed IPv6 address.
     *
     * @param string $httpHost
     * @return string
     */
    public static function normalizeHost( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $httpHost
    ): string {
        $host = strtolower(trim($httpHost));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            if ($end === false) {
                return '';
            }
            $rest = substr($host, $end + 1);
            $host = substr($host, 0, $end + 1);
            if ($rest !== '' && !preg_match('/^:\d{1,5}$/D', $rest)) {
                return '';
            }

            return preg_match('/^\[[0-9a-f:.]+\]$/D', $host) ? $host : '';
        }
        if (preg_match('/^([^:]*):\d{1,5}$/D', $host, $m)) {
            $host = $m[1];
        }
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }
        if (strlen($host) > 253 || !preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host)) {
            return '';
        }

        return $host;
    }
}
