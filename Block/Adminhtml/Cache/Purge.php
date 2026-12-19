<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Block\Adminhtml\Cache;

use DuoLabs\LeggerioConnector\Model\Config;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * Purge button block for the Cache Management page. Origin delivery: deletes the optimized copies stored in the
 * shop (the "greenlight_pages" cache type is only their fast read layer). Proxy delivery: purges the proxy.
 */
class Purge extends Template
{
    /**
     * @param Context $context
     * @param Config $config
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Show the purge button only when the module is on and the admin may purge.
     *
     * @return bool
     */
    public function canShow(): bool
    {
        return $this->config->isEnabled()
            && $this->_authorization->isAllowed('DuoLabs_LeggerioConnector::purge');
    }

    /**
     * Admin URL of the purge action.
     *
     * @return string
     */
    public function getPurgeUrl(): string
    {
        return $this->getUrl('greenlight/cache/purge');
    }
}
