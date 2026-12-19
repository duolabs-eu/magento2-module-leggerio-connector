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
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * The module's configuration section was saved (admin_system_config_changed_section_greenlight, configuration already
 * reloaded): a changed consent (Collect Field Data, Lab Measurements) is sent to the Leggerio service, see ConsentSync.
 * Never fails the save: when the service cannot be reached the admin is told, and the cron sends it again.
 */
class ConsentConfigObserver implements ObserverInterface
{
    /**
     * @param ConsentSync $consentSync
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     * @param RequestInterface|null $request The save request (hidden field with the values the form showed)
     */
    public function __construct(
        private readonly ConsentSync $consentSync,
        private readonly ManagerInterface $messageManager,
        private readonly LoggerInterface $logger,
        private readonly ?RequestInterface $request = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        try {
            $shown = ConsentSync::parseShown($this->request?->getParam(ConsentSync::SHOWN_PARAM));
            $result = $this->consentSync->onAdminSave($shown);
        } catch (\Throwable $e) {
            $this->logger->error('Leggerio: consent change not sent: ' . $e->getMessage(), ['exception' => $e]);
            $this->messageManager->addWarningMessage(
                __(
                    // phpcs:ignore Generic.Files.LineLength -- one literal, so the i18n collector finds it
                    'The consent setting is saved in this shop, but it could not be sent to the Leggerio service yet. The module sends it again within 5 minutes.'
                )
            );

            return;
        }
        if ($result === ConsentSync::RESULT_FAILED) {
            $this->messageManager->addWarningMessage(__(
                // phpcs:ignore Generic.Files.LineLength -- one literal, so the i18n collector finds it
                'The consent setting is saved in this shop, but it could not be sent to the Leggerio service yet (%1). The module sends it again within 5 minutes.',
                (string)$this->consentSync->getLastError()
            ));
        } elseif ($result === ConsentSync::RESULT_SUPERSEDED) {
            $state = $this->consentSync->state();
            $this->messageManager->addNoticeMessage(__(
                // phpcs:ignore Generic.Files.LineLength -- one literal, so the i18n collector finds it
                'A newer change made in the Leggerio dashboard is in effect (field data: %1, lab measurements: %2). The settings here were updated to it.',
                $state['rum'] ? __('on') : __('off'),
                $state['measure'] ? __('on') : __('off')
            ));
        }
    }
}
