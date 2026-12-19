<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\ScopeInterface;

/**
 * Cookie consent of the optional module DuoLabs_CookieConsent, read without its classes (no dependency).
 * When that module is enabled, switched on for the store and its integration "rum" is Yes, the field data (RUM) script
 * waits for consent to the category "analytics". Otherwise nothing changes.
 */
class ConsentGate
{
    public const MODULE = 'DuoLabs_CookieConsent';
    public const XML_PATH_ENABLED = 'duolabs_cookie_consent/general/enabled';
    public const XML_PATH_INTEGRATION = 'duolabs_cookie_consent/integrations/rum';
    public const CATEGORY = 'analytics';

    /**
     * @param ModuleManager $moduleManager
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ModuleManager $moduleManager,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * Consent category of DuoLabs_CookieConsent the RUM script waits for, or null without that integration.
     *
     * @return string|null The consent category to wait for; null when nothing waits
     */
    public function category(): ?string
    {
        if (!$this->moduleManager->isEnabled(self::MODULE)
            || !$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE)
            || !$this->scopeConfig->isSetFlag(self::XML_PATH_INTEGRATION, ScopeInterface::SCOPE_STORE)
        ) {
            return null;
        }

        return self::CATEGORY;
    }
}
