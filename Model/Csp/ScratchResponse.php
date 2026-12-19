<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Csp;

use Laminas\Http\Header\GenericHeader;
use Magento\Framework\App\Response\HttpInterface;

/**
 * A response that only keeps headers. Magento_Csp renders its policies into a response
 * (CspRendererInterface::render()); CspHeaders hands it this one to learn the headers the visitor will get,
 * without touching the real response.
 */
class ScratchResponse implements HttpInterface
{
    /** @var array<string, GenericHeader> lower-case name => header */
    private array $headers = [];

    /**
     * @inheritDoc
     */
    public function setHeader($name, $value, $replace = false)
    {
        $this->headers[strtolower((string)$name)] = new GenericHeader((string)$name, (string)$value);

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getHeader($name)
    {
        return $this->headers[strtolower((string)$name)] ?? false;
    }

    /**
     * @inheritDoc
     */
    public function clearHeader($name)
    {
        unset($this->headers[strtolower((string)$name)]);

        return $this;
    }

    /**
     * @inheritDoc
     */
    public function setHttpResponseCode($code)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getHttpResponseCode()
    {
        return 200;
    }

    /**
     * @inheritDoc
     */
    public function setStatusHeader($httpCode, $version = null, $phrase = null)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function appendBody($value)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function setBody($value)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function setRedirect($url, $code = 302)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function sendResponse()
    {
        return 0;
    }
}
