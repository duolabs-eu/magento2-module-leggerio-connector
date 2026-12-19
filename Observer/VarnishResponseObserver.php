<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\OriginDelivery;
use DuoLabs\LeggerioConnector\Model\VarnishPurger;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * controller_front_send_response_before (frontend), Varnish only: Magento does not call the page cache kernel, so
 * origin delivery hooks in right before a public response leaves for Varnish. Errors keep the original response.
 */
class VarnishResponseObserver implements ObserverInterface
{
    /**
     * @param Config $config
     * @param VarnishPurger $varnishPurger
     * @param OriginDelivery $originDelivery
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly VarnishPurger $varnishPurger,
        private readonly OriginDelivery $originDelivery,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $response = $observer->getEvent()->getData('response');
            if (!$response instanceof HttpResponse
                || !$this->config->isOriginActive()
                || !$this->varnishPurger->isVarnish()
            ) {
                return;
            }
            $this->originDelivery->onVarnishResponse($response);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: origin delivery skipped: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
