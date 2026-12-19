<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Controller\Adminhtml\Cache;

use DuoLabs\LeggerioConnector\Api\ApiClientInterface;
use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\CopyPurger;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Action\HttpPostActionInterface;

/**
 * "Purge Leggerio cache" button on System > Cache Management. POST only; the form key is validated
 * by the backend action base class (CSRF). Origin delivery: deletes the optimized copies stored in the shop
 * (refreshing the "greenlight_pages" cache type drops only the fast read layer). Proxy delivery: purges the proxy.
 */
class Purge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'DuoLabs_LeggerioConnector::purge';

    /**
     * @param Context $context
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param CopyPurger $copyPurger
     */
    public function __construct(
        Context $context,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly CopyPurger $copyPurger
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        if ($this->config->isOriginMode()) {
            try {
                $this->messageManager->addSuccessMessage(__(
                    '%1 optimized copies were deleted; the pages will be optimized again.',
                    $this->copyPurger->purgeAll()
                ));
            } catch (\Throwable $e) {
                $this->messageManager->addErrorMessage(
                    __('The optimized copies could not be deleted: %1', $e->getMessage())
                );
            }
        } elseif ($this->apiClient->purge([], [], true)->isSuccess()) {
            $this->messageManager->addSuccessMessage(__('The Leggerio cache purge was requested.'));
        } else {
            $this->messageManager->addErrorMessage(
                __('Leggerio purge failed. Check the service URL and API key; details are in the log.')
            );
        }

        /** @var Redirect $redirect */
        $redirect = $this->resultRedirectFactory->create();

        return $redirect->setPath('adminhtml/cache');
    }
}
