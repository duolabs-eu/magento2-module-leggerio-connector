<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model\Config\Backend;

use DuoLabs\LeggerioConnector\Model\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * The service URL is saved only when it is https (http only for a local host: Config::isAllowedServiceUrl()). The API
 * key and the page HTML are sent to this address; the admin's validate-url check runs in the browser only and accepts
 * http.
 */
class ServiceUrl extends Value
{
    /**
     * @inheritDoc
     *
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = rtrim(trim((string)$this->getValue()), '/');
        if ($value !== '' && !Config::isAllowedServiceUrl($value)) {
            throw new LocalizedException(__(
                'The Leggerio service URL must start with https:// (http:// only for localhost and .test hosts).'
            ));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }
}
