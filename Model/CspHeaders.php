<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use DuoLabs\LeggerioConnector\Model\Csp\ScratchResponse;
use Magento\Csp\Api\CspRendererInterface;
use Magento\Framework\App\Response\HttpInterface as HttpResponse;
use Psr\Log\LoggerInterface;

/**
 * Enforced Content-Security-Policy headers of a page response, for the "csp" field of POST /__gl/api/optimize:
 * the service needs them to know whether the early first frame is allowed.
 *
 * Magento_Csp writes its headers in the observer of controller_front_send_response_before, after this module
 * has seen the response, so they are not on it yet. The renderer of Magento_Csp is run on a scratch response
 * here: it collects the same policies (config, whitelists, the ones added while the page was rendered, the
 * connector's own ServiceHostCollector) and writes the same header. Headers already on the real response
 * (set by another module, or by the observer when it ran first) are kept, and a value that is on both is sent
 * once. Content-Security-Policy-Report-Only is never read.
 */
class CspHeaders
{
    public const HEADER = 'Content-Security-Policy';
    /** Limits of the contract: more is answered with 400 invalid_csp. */
    public const MAX_VALUES = 8;
    public const MAX_VALUE_BYTES = 16384;

    /**
     * @param Config $config
     * @param CspRendererInterface $renderer
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly CspRendererInterface $renderer,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Content-Security-Policy values enforced on the page, or null when they are not known.
     *
     * @param HttpResponse $response The response whose HTML is submitted
     * @return string[]|null One value per enforced header, [] when the page has none; null when the final
     *                       headers are not known (another layer adds a policy, the limits are exceeded, the
     *                       policies could not be collected): the field is then not sent
     */
    public function enforced(HttpResponse $response): ?array
    {
        if ($this->config->isCspExternal()) {
            return null;
        }
        try {
            $values = self::combine(self::valuesOf($response), $this->rendered());
        } catch (\Throwable $e) {
            $this->logger->debug('Leggerio: Content-Security-Policy of the page not collected: ' . $e->getMessage());

            return null;
        }
        if (count($values) > self::MAX_VALUES) {
            return null;
        }
        foreach ($values as $value) {
            if (strlen($value) > self::MAX_VALUE_BYTES) {
                return null;
            }
        }

        return $values;
    }

    /**
     * Stable identity of a list of values (stored with the page to notice a changed policy). Nonces and hashes of
     * inline scripts are left out: they differ from render to render (and a page cache hit has none), the policy does
     * not.
     *
     * @param string[] $csp
     * @return string
     */
    public static function hash(array $csp): string // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        $plain = array_map(static function (string $value): string {
            $value = (string)preg_replace("/'(?:nonce-|sha(?:256|384|512)-)[^']*'/", '', $value);

            $value = (string)preg_replace('/[ \t]+/', ' ', $value);

            return trim(str_replace(' ;', ';', $value));
        }, array_values($csp));

        return hash('sha256', (string)json_encode($plain, JSON_UNESCAPED_SLASHES));
    }

    /**
     * What Magento_Csp writes into a response that has no policy yet.
     *
     * @return string|null
     */
    private function rendered(): ?string
    {
        $scratch = new ScratchResponse();
        $this->renderer->render($scratch);
        $values = self::valuesOf($scratch);

        return $values === [] ? null : $values[0];
    }

    /**
     * The headers the visitor gets: Magento_Csp merges its policies into the first Content-Security-Policy header
     * the response already has (SimplePolicyHeaderRenderer: its own value first, then the existing one). When that
     * has happened already (the response carries what the renderer writes), nothing is added.
     *
     * @param string[] $existing Values of the headers the response has now
     * @param string|null $rendered
     * @return string[]
     */
    private static function combine( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        array $existing,
        ?string $rendered
    ): array {
        if ($rendered === null) {
            return $existing;
        }
        if ($existing === []) {
            return [$rendered];
        }
        if (str_contains($existing[0], $rendered)) {
            return $existing;
        }
        $existing[0] = $rendered . ' ' . $existing[0];

        return $existing;
    }

    /**
     * Distinct Content-Security-Policy header values of the response.
     *
     * @param HttpResponse $response
     * @return string[]
     */
    private static function valuesOf( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        HttpResponse $response
    ): array {
        $header = $response->getHeader(self::HEADER);
        if ($header === false || $header === null) {
            return [];
        }
        $headers = $header instanceof \Traversable ? iterator_to_array($header, false) : [$header];
        $values = [];
        foreach ($headers as $one) {
            $value = trim((string)$one->getFieldValue());
            if ($value !== '' && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
