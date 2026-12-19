<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Assets;

use Magento\Framework\HTTP\ClientFactory;

/**
 * Downloads one optimized resource from the service (Magento's curl client). Never throws.
 *
 * Connect timeout 5 s, total timeout as given (at most 15 s), no redirects, http(s) only, size cap enforced while
 * receiving (curl aborts the transfer) and checked again afterwards.
 */
class AssetDownloader
{
    public const CONNECT_TIMEOUT = 5;
    public const TIMEOUT = 15;
    public const MAX_BYTES = 8388608;
    public const ACCEPT_DEFAULT = 'image/webp,font/woff2,font/woff,*/*;q=0.5';
    public const ACCEPT_AVIF = 'image/avif';
    public const ACCEPT_CSS = 'text/css';

    /**
     * @param ClientFactory $clientFactory
     */
    public function __construct(private readonly ClientFactory $clientFactory)
    {
    }

    /**
     * Download an http(s) asset with size and time limits.
     *
     * @param string $url
     * @param int $timeout Total seconds (capped at TIMEOUT)
     * @param int $maxBytes Size cap (capped at MAX_BYTES)
     * @param string $accept Accept header (ACCEPT_AVIF for an explicit f=avif link)
     * @return array{ok: bool, body: string, contentType: string, error: string|null}
     */
    public function download(
        string $url,
        int $timeout = self::TIMEOUT,
        int $maxBytes = self::MAX_BYTES,
        string $accept = self::ACCEPT_DEFAULT
    ): array {
        $timeout = max(1, min(self::TIMEOUT, $timeout));
        $maxBytes = max(1, min(self::MAX_BYTES, $maxBytes));
        if (!preg_match('#^https?://#i', $url)) {
            return $this->failure('not an http(s) URL');
        }
        try {
            $client = $this->clientFactory->create();
            $client->setTimeout($timeout);
            $client->setOption(CURLOPT_CONNECTTIMEOUT, min(self::CONNECT_TIMEOUT, $timeout));
            $client->setOption(CURLOPT_FOLLOWLOCATION, false);
            $client->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            $client->setOption(CURLOPT_MAXFILESIZE, $maxBytes);
            $client->setOption(CURLOPT_NOPROGRESS, false);
            $client->setOption(
                CURLOPT_PROGRESSFUNCTION,
                // Non-zero aborts the transfer: also for responses without Content-Length.
                static fn ($handle, $downloadTotal, $downloaded) => $downloaded > $maxBytes ? 1 : 0
            );
            $client->setHeaders(['Accept' => $accept]);
            $client->get($url);

            $status = (int)$client->getStatus();
            $body = (string)$client->getBody();
            if ($status !== 200) {
                return $this->failure('HTTP ' . $status);
            }
            if ($body === '') {
                return $this->failure('empty response');
            }
            if (strlen($body) > $maxBytes) {
                return $this->failure('larger than ' . $maxBytes . ' bytes');
            }

            return [
                'ok' => true,
                'body' => $body,
                'contentType' => $this->contentType((array)$client->getHeaders()),
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return $this->failure($e->getMessage());
        }
    }

    /**
     * Media type from the Content-Type header, lowercase and without parameters.
     *
     * @param array<string,mixed> $headers
     * @return string Media type in lower case without parameters
     */
    private function contentType(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string)$name, 'Content-Type') === 0 && is_string($value)) {
                return strtolower(trim(explode(';', $value, 2)[0]));
            }
        }

        return '';
    }

    /**
     * Download result for an error.
     *
     * @param string $error
     * @return array{ok: bool, body: string, contentType: string, error: string|null}
     */
    private function failure(string $error): array
    {
        return ['ok' => false, 'body' => '', 'contentType' => '', 'error' => $error];
    }
}
