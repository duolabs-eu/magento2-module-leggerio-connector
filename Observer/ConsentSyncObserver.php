<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Observer;

use DuoLabs\LeggerioConnector\Model\ConsentSync;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Opening the module's configuration section (controller_action_predispatch_adminhtml_system_config_edit with
 * section=greenlight) takes over the consent in effect on the service first, so the form shows the current values
 * and where they were last changed (ConsentSync::sync()). At most ConsentSync::ADMIN_TIMEOUT seconds per call, and no
 * second call when /status does not answer. Never fails the page.
 */
class ConsentSyncObserver implements ObserverInterface
{
    public const SECTION = 'greenlight';

    /**
     * @param ConsentSync $consentSync
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ConsentSync $consentSync,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $request = $observer->getEvent()->getData('request');
        if (!$request instanceof RequestInterface || $request->getParam('section') !== self::SECTION) {
            return;
        }
        try {
            $this->consentSync->sync(ConsentSync::ADMIN_TIMEOUT);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: consent not synced: ' . $e->getMessage(), ['exception' => $e]);
        }
    }
}
