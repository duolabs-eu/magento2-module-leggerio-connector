<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Plugin\PageCache;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\OriginDelivery;
use DuoLabs\LeggerioConnector\Model\RequestKeyValidator;
use Magento\Framework\App\PageCache\Kernel;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Psr\Log\LoggerInterface;

/**
 * Delivery mode "origin" (default): serves optimized copies on page cache hits and submits stored pages, see
 * OriginDelivery. Errors never reach the visitor: the original response is kept and the error is logged once.
 *
 * Delivery mode "proxy" (v0.1 behaviour, below): tells Greenlight, for requests carrying a valid x-gl-key,
 * whether Magento itself treats the response as publicly cacheable, and with which cache tags.
 *
 * Magento\Framework\App\PageCache\Kernel::process() saves a response to the built-in page cache only
 * when its Cache-Control is "public, s-maxage=N"; it then rewrites the headers to no-store and clears
 * X-Magento-Tags. From the outside a public page and a private one (cart, quote, account, any layout with
 * cacheable="false") look the same, and private pages even keep "X-Magento-Tags: FPC". So the decision
 * is captured here, before the kernel rewrites the headers, and reported explicitly.
 */
class KernelPlugin
{
    public const TAGS_HEADER = 'X-Magento-Tags';
    public const CACHEABLE_HEADER = 'X-GL-Cacheable';
    public const TTL_HEADER = 'X-GL-TTL';

    /**
     * @var bool
     */
    private bool $errorLogged = false;

    /**
     * @param RequestKeyValidator $keyValidator
     * @param HttpRequest $request
     * @param Config $config
     * @param OriginDelivery $originDelivery
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RequestKeyValidator $keyValidator,
        private readonly HttpRequest $request,
        private readonly Config $config,
        private readonly OriginDelivery $originDelivery,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Serve optimized copies on a page cache hit (origin mode) or skip the cache for the service (proxy mode).
     *
     * Origin mode: the cache read always happens; a hit gets the optimized copy when one exists, a miss has the
     * generation of its page row read before the render (OriginDelivery::beforeRender()).
     *
     * Proxy mode: cached FPC entries have the header already stripped, so Greenlight requests skip the cache read,
     * render the page and get fresh tags (the result is saved to FPC as usual).
     *
     * @param Kernel $subject
     * @param callable $proceed
     * @return \Magento\Framework\App\Response\Http|false
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundLoad(Kernel $subject, callable $proceed)
    {
        if ($this->isOriginActive()) {
            $response = $proceed();
            try {
                if ($response instanceof HttpResponse) {
                    $this->originDelivery->afterLoad($response);
                } elseif ($response === false) {
                    // Miss: the page is rendered next; read its row generation before that (no query on a hit).
                    $this->originDelivery->beforeRender();
                }
            } catch (\Throwable $e) {
                $this->logOnce($e);
            }

            return $response;
        }

        if ($this->keyValidator->isValid($this->request)) {
            return false;
        }

        return $proceed();
    }

    /**
     * Origin mode: a page stored by the kernel is submitted after the response is sent (no X-GL-* report headers).
     *
     * Proxy mode: report cacheability, TTL and tags of a public response; private responses get no signal at all.
     *
     * The FPC entry is saved inside process() before the headers are added, so the stored copy stays
     * free of them and they are never served to ordinary visitors.
     *
     * @param Kernel $subject
     * @param callable $proceed
     * @param HttpResponse $response
     * @return void
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundProcess(Kernel $subject, callable $proceed, HttpResponse $response): void
    {
        $tags = $this->headerValue($response, self::TAGS_HEADER);
        $cacheControl = $this->headerValue($response, 'Cache-Control');

        $proceed($response);

        if ($this->isOriginActive()) {
            try {
                $this->originDelivery->afterProcess($response, $cacheControl, $tags);
            } catch (\Throwable $e) {
                $this->logOnce($e);
            }

            return;
        }

        if (!$this->keyValidator->isValid($this->request)) {
            return;
        }
        // Same condition Kernel::process() uses to decide that a page may be stored.
        if (!preg_match('/public.*s-maxage=(\d+)/', $cacheControl, $matches)) {
            return;
        }
        if (!$this->request->isGet() && !$this->request->isHead()) {
            return;
        }
        $response->setHeader(self::CACHEABLE_HEADER, '1', true);
        $response->setHeader(self::TTL_HEADER, $matches[1], true);
        if ($tags !== '') {
            $response->setHeader(self::TAGS_HEADER, $tags, true);
        }
    }

    /**
     * Whether origin delivery is active (false when the configuration cannot be read).
     *
     * @return bool
     */
    private function isOriginActive(): bool
    {
        try {
            return $this->config->isOriginActive();
        } catch (\Throwable $e) {
            $this->logOnce($e);

            return false;
        }
    }

    /**
     * Log the first origin delivery error of the request only.
     *
     * @param \Throwable $e
     * @return void
     */
    private function logOnce(\Throwable $e): void
    {
        if ($this->errorLogged) {
            return;
        }
        $this->errorLogged = true;
        $this->logger->error('Leggerio: origin delivery skipped: ' . $e->getMessage(), ['exception' => $e]);
    }

    /**
     * Value of a response header ('' when absent).
     *
     * @param HttpResponse $response
     * @param string $name
     * @return string
     */
    private function headerValue(HttpResponse $response, string $name): string
    {
        $header = $response->getHeader($name);

        return $header ? (string)$header->getFieldValue() : '';
    }
}
