<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Setup\Patch\Data;

use DuoLabs\LeggerioConnector\Model\Config;
use Magento\AdminNotification\Model\InboxFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 0.8.0: field data needs the client's consent, so greenlight/field/rum_enabled is off by default (it was on). A
 * stored "1" from an older version is not a consent: saving the section once stored the old default. It is set to "0"
 * once, at the upgrade; otherwise the first sync would send it to the service as the client's choice
 * (ConsentSync). The client switches it on again here or in the Leggerio dashboard. Lab measurements
 * (measure_enabled) are new and untouched. A second run changes nothing (Magento runs a data patch once anyway).
 *
 * The reset is not the client's choice: no consent time is recorded and nothing is sent to the service (no network
 * call in setup:upgrade). The first sync then takes over a consent given in the Leggerio panel (rum = 1, source
 * panel), whatever its time (ConsentSync::sync()). Only when a value was actually reset, the admin gets one
 * notification (Magento's inbox: shown once in the header, closed with "Mark as Read").
 */
class ResetFieldDataConsent implements DataPatchInterface
{
    public const NOTICE_TITLE = 'Leggerio: field data (RUM) and lab measurements are now off by default';

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param InboxFactory|null $inboxFactory Null in tests without Magento_AdminNotification
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly ?InboxFactory $inboxFactory = null
    ) {
    }

    /**
     * Switch field data off until the client consents again, and notify the admin.
     *
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();
        $reset = (int)$connection->update(
            $this->moduleDataSetup->getTable('core_config_data'),
            ['value' => '0'],
            ['path = ?' => Config::XML_PATH_RUM_ENABLED, 'value <> ?' => '0']
        );
        if ($reset > 0) {
            $this->notify();
        }

        return $this;
    }

    /**
     * One admin notification; a failure must not stop setup:upgrade.
     *
     * @return void
     */
    private function notify(): void
    {
        try {
            $this->inboxFactory?->create()->addMajor(
                self::NOTICE_TITLE,
                'Leggerio Connector 0.8.0 collects field data of real visitors (RUM) and runs lab measurements only'
                . ' with your consent. Field data was switched on before and is now switched off. To switch it (and'
                . ' the lab measurements) on again: Stores > Configuration > Leggerio > Page Speed Service > Field'
                . ' Data, Lab Measurements and Split Test, or on the site page of the Leggerio panel. If it was'
                . ' already switched on in the Leggerio panel, the module takes that over within 5 minutes.'
            );
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- notice is optional
            // The notification is a courtesy: the reset itself is done.
        }
    }

    /**
     * No patches must run before this one.
     *
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * No old names of this patch.
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
