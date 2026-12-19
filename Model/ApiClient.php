<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Licence\LeaseReceiver;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Greenlight control API client over Magento\Framework\HTTP\ClientInterface (curl).
 *
 * Never throws: a failing service must not break product saves, reindexes or cache cleans.
 *
 * Every response body (also error bodies such as 402 licence_inactive) may carry a licence "lease"; it is handed
 * to LeaseReceiver here, the single place where leases enter the module. Exception: /status, whose "lease" is only
 * a display summary.
 */
class ApiClient implements ApiClientInterface
{
    public const TIMEOUT = 3;
    public const OPTIMIZE_CONNECT_TIMEOUT = 5;
    public const OPTIMIZE_TIMEOUT = 20;
    public const RESULTS_CONNECT_TIMEOUT = 5;
    public const RESULTS_TIMEOUT = 20;
    public const ACK_TIMEOUT = 10;
    public const UPLOAD_TIMEOUT = 20;
    public const HEADER_ASSET_URL = 'X-GL-Asset-Url';
    public const HEADER_ASSET_SHA256 = 'X-GL-Sha256';
    public const MAX_RESULTS_LIMIT = 100;
    public const MAX_MEASUREMENTS_LIMIT = 1000;
    public const API_PREFIX = '/__gl/api';
    public const HEADER_KEY = 'x-gl-key';
    /** The client's consent as this module has it, on every keyed call; the service only compares it (0.8.0). */
    public const HEADER_CONSENT = 'x-gl-consent';
    public const ERROR_PLAN_REQUIRED = 'plan_required';
    /** 409 of POST /measurements/request (and the local refusal) while the client has not consented to measurements. */
    public const ERROR_MEASURE_CONSENT_OFF = 'measure_consent_off';
    public const CONSENT_PATH = '/consent';

    /**
     * @param Config $config
     * @param ClientFactory $clientFactory
     * @param LeaseReceiver $leaseReceiver
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly ClientFactory $clientFactory,
        private readonly LeaseReceiver $leaseReceiver,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function purge(array $tags = [], array $urls = [], bool $all = false, ?bool $soft = null): ApiResult
    {
        $body = [];
        if ($all) {
            $body['all'] = true;
        } else {
            $tags = $this->cleanList($tags);
            $urls = $this->cleanList($urls);
            if ($tags === [] && $urls === []) {
                return ApiResult::failure('Nothing to purge.');
            }
            if ($tags !== []) {
                $body['tags'] = $tags;
            }
            if ($urls !== []) {
                $body['urls'] = $urls;
            }
        }
        $body['soft'] = $soft ?? $this->safeIsSoftPurge();

        return $this->request('POST', '/purge', $body);
    }

    /**
     * @inheritDoc
     */
    public function warmup(array $urls = [], ?string $sitemap = null): ApiResult
    {
        $urls = $this->cleanList($urls);
        $body = [];
        if ($urls !== []) {
            $body['urls'] = $urls;
        }
        if ($sitemap !== null && $sitemap !== '') {
            $body['sitemap'] = $sitemap;
        }
        if ($body === []) {
            return ApiResult::failure('Nothing to warm up.');
        }

        return $this->request('POST', '/warmup', $body);
    }

    /**
     * @inheritDoc
     */
    public function status(?int $timeout = null): ApiResult
    {
        $timeout = $timeout === null ? self::TIMEOUT : max(1, $timeout);
        // The /status "lease" is a display summary ({active, until}), not a signed lease: never hand it to the
        // receiver.
        return $this->request('GET', '/status', null, $timeout, $timeout, false);
    }

    /**
     * @inheritDoc
     */
    public function optimize(array $payload): ApiResult
    {
        $body = [];
        foreach (['ref', 'url', 'html'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || $payload[$field] === '') {
                return ApiResult::failure(sprintf('Field "%s" is required.', $field));
            }
            $body[$field] = $payload[$field];
        }
        $tags = $this->cleanList(is_array($payload['tags'] ?? null) ? $payload['tags'] : []);
        if ($tags !== []) {
            $body['tags'] = $tags;
        }
        $devices = $this->cleanList(is_array($payload['devices'] ?? null) ? $payload['devices'] : []);
        if ($devices !== []) {
            $body['devices'] = $devices;
        }
        // Optional since 0.3.1 (queue priority, template reuse); the submitter has already validated them.
        foreach (['reason', 'pageType', 'template', 'assetVersion'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field]) && $payload[$field] !== '') {
                $body[$field] = $payload[$field];
            }
        }
        // Since 0.5.1: the enforced Content-Security-Policy values of the page; [] (no policy) is sent,
        // absent = unknown.
        if (is_array($payload['csp'] ?? null)) {
            $body['csp'] = array_values(array_filter($payload['csp'], 'is_string'));
        }
        // 0.9.0: what the module can do for the render (upload_assets) and whether the shop's fonts may be subset.
        $capabilities = $this->cleanList(is_array($payload['capabilities'] ?? null) ? $payload['capabilities'] : []);
        if ($capabilities !== []) {
            $body['capabilities'] = $capabilities;
        }
        if (is_bool($payload['fontSubset'] ?? null)) {
            $body['fontSubset'] = $payload['fontSubset'];
        }

        return $this->request(
            'POST',
            '/optimize',
            $body,
            self::OPTIMIZE_TIMEOUT,
            self::OPTIMIZE_CONNECT_TIMEOUT
        );
    }

    /**
     * @inheritDoc
     */
    public function results(int $limit = 20): ApiResult
    {
        $limit = max(1, min(self::MAX_RESULTS_LIMIT, $limit));

        return $this->request(
            'GET',
            '/results?limit=' . $limit,
            null,
            self::RESULTS_TIMEOUT,
            self::RESULTS_CONNECT_TIMEOUT
        );
    }

    /**
     * @inheritDoc
     */
    public function ack(array $ids, array $commands = [], array $commandResults = []): ApiResult
    {
        $ids = $this->cleanList($ids);
        $commands = $this->cleanList($commands);
        if ($ids === [] && $commands === []) {
            return ApiResult::failure('Nothing to acknowledge.');
        }
        $body = [];
        if ($ids !== []) {
            $body['ids'] = $ids;
        }
        if ($commands !== []) {
            $body['commands'] = $commands;
        }
        $results = array_intersect_key($commandResults, array_flip($commands));
        if ($results !== []) {
            $body['commandResults'] = $results;
        }

        return $this->request('POST', '/results/ack', $body, self::ACK_TIMEOUT);
    }

    /**
     * @inheritDoc
     */
    public function uploadAsset(string $url, string $contentType, string $body): ApiResult
    {
        try {
            if (!$this->config->isConfigured()) {
                return ApiResult::failure('Service URL or API key is not configured.');
            }
            $client = $this->clientFactory->create();
            $this->prepare($client, self::UPLOAD_TIMEOUT, self::TIMEOUT);
            $gzip = gzencode($body, 6);
            $client->setHeaders([
                self::HEADER_KEY => $this->config->getApiKey(),
                self::HEADER_CONSENT => $this->consentHeader(),
                'Content-Type' => $contentType,
                'Content-Encoding' => 'gzip',
                'Accept' => 'application/json',
                self::HEADER_ASSET_URL => $url,
                self::HEADER_ASSET_SHA256 => hash('sha256', $body),
            ]);
            // PUT (agreed with the service, 19.12.2026): the client has no put(); the method is overridden on post().
            $client->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            $client->post($this->config->getServiceUrl() . self::API_PREFIX . '/assets', $gzip === false ? $body : $gzip);
            $status = (int)$client->getStatus();
            $data = json_decode((string)$client->getBody(), true);
            $data = is_array($data) ? $data : [];
            if ($status < 200 || $status >= 300) {
                $code = is_string($data['error'] ?? null) ? ' ' . $data['error'] : '';

                return ApiResult::failure(sprintf('HTTP %d%s', $status, $code), $status, $data);
            }

            return ApiResult::ok($status, $data);
        } catch (\Throwable $e) {
            return ApiResult::failure($e->getMessage());
        }
    }

    /**
     * @inheritDoc
     */
    public function progress(array $payload): ApiResult
    {
        return $this->request('POST', '/progress', $payload);
    }

    /**
     * @inheritDoc
     */
    public function measurements(?string $since = null, int $limit = 500): ApiResult
    {
        $query = ['limit' => max(1, min(self::MAX_MEASUREMENTS_LIMIT, $limit))];
        if ($since !== null && $since !== '') {
            $query['since'] = $since;
        }

        return $this->request(
            'GET',
            '/measurements?' . http_build_query($query),
            null,
            self::RESULTS_TIMEOUT,
            self::RESULTS_CONNECT_TIMEOUT
        );
    }

    /**
     * @inheritDoc
     */
    public function requestMeasurements(array $urls = []): ApiResult
    {
        // No consent to lab measurements here: nothing is asked of the service (it would answer 409 anyway).
        if (!$this->safeIsMeasureEnabled()) {
            return ApiResult::failure(
                'Lab measurements are switched off (Field Data and Measurements > Lab Measurements).',
                null,
                ['error' => self::ERROR_MEASURE_CONSENT_OFF, 'local' => true]
            );
        }
        $urls = $this->cleanList($urls);

        return $this->request(
            'POST',
            '/measurements/request',
            $urls === [] ? [] : ['urls' => $urls],
            self::ACK_TIMEOUT
        );
    }

    /**
     * @inheritDoc
     */
    public function consent(bool $rum, bool $measure, string $at, ?int $timeout = null): ApiResult
    {
        $timeout = $timeout === null ? self::TIMEOUT : max(1, $timeout);
        // A service older than the consent API answers 404 "not found": quiet, the local settings apply.
        return $this->request(
            'POST',
            self::CONSENT_PATH,
            ['rum' => $rum ? 1 : 0, 'measure' => $measure ? 1 : 0, 'at' => $at],
            $timeout,
            $timeout,
            true,
            true
        );
    }

    /**
     * @inheritDoc
     */
    public function rum(?string $since = null): ApiResult
    {
        // The service answers 422 for anything but a real date; a malformed value asks for the whole period.
        $query = $since !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) ? '?since=' . $since : '';

        return $this->request('GET', '/rum' . $query, null, self::RESULTS_TIMEOUT, self::RESULTS_CONNECT_TIMEOUT);
    }

    /**
     * @inheritDoc
     */
    public function benchmark(): ApiResult
    {
        return $this->request('GET', '/benchmark', null, self::RESULTS_TIMEOUT, self::RESULTS_CONNECT_TIMEOUT);
    }

    /**
     * Send a request to the service and wrap the answer (or the error) in an ApiResult.
     *
     * @param string $method
     * @param string $path
     * @param array<string,mixed>|null $body
     * @param int $timeout Total seconds
     * @param int $connectTimeout Seconds
     * @param bool $acceptLease Hand the body's "lease" field to the LeaseReceiver
     * @param bool $quietNotFound A 404 is not logged (an endpoint an older service does not have)
     * @return ApiResult
     */
    private function request(
        string $method,
        string $path,
        ?array $body = null,
        int $timeout = self::TIMEOUT,
        int $connectTimeout = self::TIMEOUT,
        bool $acceptLease = true,
        bool $quietNotFound = false
    ): ApiResult {
        $url = '';
        try {
            if (!$this->config->isConfigured()) {
                $this->logger->warning('Leggerio: service URL or API key is not configured, request skipped.');

                return ApiResult::failure('Service URL or API key is not configured.');
            }

            $url = $this->config->getServiceUrl() . self::API_PREFIX . $path;
            $client = $this->clientFactory->create();
            $this->prepare($client, $timeout, $connectTimeout);

            if ($method === 'POST') {
                $client->post(
                    $url,
                    json_encode(
                        $body ?? [],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    )
                );
            } else {
                $client->get($url);
            }

            $status = (int)$client->getStatus();
            $raw = (string)$client->getBody();
            if ($status < 200 || $status >= 300) {
                $error = $raw === '' ? null : json_decode($raw, true);
                $error = is_array($error) ? $error : [];
                if (!self::isQuietError($status, $error) && !($quietNotFound && $status === 404)) {
                    $this->logger->warning(
                        sprintf('Leggerio: %s %s returned HTTP %d', $method, LogUrl::strip($url), $status),
                        ['body' => mb_substr($raw, 0, 500)]
                    );
                }
                if ($acceptLease) {
                    $this->receiveLease($error);
                }
                $code = is_string($error['error'] ?? null) ? ' ' . $error['error'] : '';

                return ApiResult::failure(sprintf('HTTP %d%s', $status, $code), $status, $error);
            }

            $data = $raw === '' ? [] : json_decode($raw, true);
            $data = is_array($data) ? $data : [];
            if ($acceptLease) {
                $this->receiveLease($data);
            }

            return ApiResult::ok($status, $data);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Leggerio: %s %s failed: %s', $method, LogUrl::strip($url), $e->getMessage()),
                ['exception' => $e]
            );

            return ApiResult::failure($e->getMessage());
        }
    }

    /**
     * Check whether the error answer means "feature not available here" rather than a failure.
     *
     * An answer that means "this feature is not available here", not a failure: 404 rum_off / benchmark_off
     * (service started without the feature), 402 plan_required (not in the account's plan), 409 measure_consent_off
     * (the client has not consented to lab measurements, 0.8.0).
     *
     * @param int $status
     * @param array<string,mixed> $error
     * @return bool
     */
    public static function isQuietError( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        int $status,
        array $error
    ): bool {
        $code = $error['error'] ?? null;

        return ($status === 404 && in_array($code, ['rum_off', 'benchmark_off'], true))
            || ($status === 402 && $code === self::ERROR_PLAN_REQUIRED)
            || ($status === 409 && $code === self::ERROR_MEASURE_CONSENT_OFF);
    }

    /**
     * Hand a lease found in the answer to the lease receiver.
     *
     * @param array<string,mixed> $data Decoded response body
     * @return void
     */
    private function receiveLease(array $data): void
    {
        if (array_key_exists('lease', $data) && $data['lease'] !== null) {
            $this->leaseReceiver->receive($data['lease']);
        }
    }

    /**
     * Set timeouts, encoding and headers (API key, consent) on the HTTP client.
     *
     * @param ClientInterface $client
     * @param int $timeout
     * @param int $connectTimeout
     * @return void
     */
    private function prepare(ClientInterface $client, int $timeout, int $connectTimeout): void
    {
        $client->setTimeout($timeout);
        $client->setOption(CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        $client->setOption(CURLOPT_FOLLOWLOCATION, false);
        // Empty string: curl sends Accept-Encoding with every encoding it supports (gzip, deflate, br when built
        // with brotli) and decodes the answer itself, so getBody() is plain JSON. Page copies in results() are
        // large HTML; the service compresses them.
        $client->setOption(CURLOPT_ENCODING, '');
        $client->setHeaders([
            self::HEADER_KEY => $this->config->getApiKey(),
            self::HEADER_CONSENT => $this->consentHeader(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);
    }

    /**
     * Value of the X-GL-Consent header: the local copy of the client's consent.
     *
     * X-GL-Consent: "v=1; rum=0|1; measure=0|1", the local copy of the client's consent. The service only compares it
     * with the state in effect (it never switches anything); an older service ignores it.
     *
     * @return string
     */
    public function consentHeader(): string
    {
        try {
            $rum = $this->config->isRumEnabled();
            $measure = $this->config->isMeasureEnabled();
        } catch (\Throwable) {
            $rum = $measure = false;
        }

        return sprintf('v=1; rum=%d; measure=%d', $rum ? 1 : 0, $measure ? 1 : 0);
    }

    /**
     * Whether lab measurements are on (false when the setting cannot be read).
     *
     * @return bool
     */
    private function safeIsMeasureEnabled(): bool
    {
        try {
            return $this->config->isMeasureEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether purges are soft (true when the setting cannot be read).
     *
     * @return bool
     */
    private function safeIsSoftPurge(): bool
    {
        try {
            return $this->config->isSoftPurge();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Unique non-empty strings, reindexed.
     *
     * @param array<int|string,mixed> $values
     * @return string[]
     */
    private function cleanList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '') {
                $result[$value] = true;
            }
        }

        return array_map('strval', array_keys($result));
    }
}
