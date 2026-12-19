<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\HTTP\ClientFactory;

/**
 * GET of a page of the own shop as an anonymous visitor (no cookies), used by the warm-up and greenlight:submit.
 *
 * A request with a token also carries the Varnish warm key (X-GL-Warm, VarnishWarmKey) once it exists, so the VCL
 * snippet of 0.8.2 passes it to Magento uncached and lets the feedback headers through (0.8.2).
 */
class PageFetcher
{
    public const DESKTOP_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
        . ' Chrome/124.0.0.0 Safari/537.36 GreenlightWarmup/' . Config::MODULE_VERSION;
    public const MOBILE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15'
        . ' (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1 GreenlightWarmup/' . Config::MODULE_VERSION;
    public const DEFAULT_TIMEOUT = 20;
    public const CONNECT_TIMEOUT = 5;

    /**
     * @param ClientFactory $clientFactory
     * @param Config $config
     * @param VarnishWarmKey $warmKey
     */
    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Config $config,
        private readonly VarnishWarmKey $warmKey
    ) {
    }

    /**
     * Request a page of the shop (no redirects) and return its status and headers.
     *
     * @param string $url
     * @param string $userAgent
     * @param string|null $token X-GL-Token value
     * @param int $timeout
     * @return array{status: int, headers: array<string, string>, error: string|null}
     *         status 0 on a network error; header names lowercased
     */
    public function fetch(
        string $url,
        string $userAgent,
        ?string $token = null,
        int $timeout = self::DEFAULT_TIMEOUT
    ): array {
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout(max(1, $timeout));
            $client->setOption(CURLOPT_CONNECTTIMEOUT, min(self::CONNECT_TIMEOUT, max(1, $timeout)));
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            $headers = ['User-Agent' => $userAgent, 'Accept' => 'text/html'];
            if ($token !== null) {
                $headers[AccessToken::HEADER] = $token;
                $warmKey = $this->warmKey->get();
                if ($warmKey !== null) {
                    $headers[VarnishWarmKey::HEADER] = $warmKey;
                }
            }
            $client->setHeaders($headers);
            $this->authorize($client);
            $client->get($url);

            $result = [];
            foreach ((array)$client->getHeaders() as $name => $value) {
                $result[strtolower((string)$name)] = is_array($value) ? (string)end($value) : (string)$value;
            }

            return ['status' => (int)$client->getStatus(), 'headers' => $result, 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => 0, 'headers' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Body of a GET (sitemaps); null on any error or non-200 answer.
     *
     * @param string $url
     * @param int $timeout
     * @return string|null
     */
    public function fetchBody(string $url, int $timeout = self::DEFAULT_TIMEOUT): ?string
    {
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout($timeout);
            $client->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            $client->setHeaders(['User-Agent' => self::DESKTOP_USER_AGENT]);
            $this->authorize($client);
            $client->get($url);

            return (int)$client->getStatus() === 200 ? (string)$client->getBody() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Password-protected shops (staging): send the configured HTTP Basic login with the module's own requests.
     *
     * @param \Magento\Framework\HTTP\ClientInterface $client
     * @return void
     */
    private function authorize($client): void
    {
        $auth = $this->config->getOwnHttpAuth();
        if ($auth !== null) {
            $client->setCredentials($auth[0], $auth[1]);
        }
    }
}
