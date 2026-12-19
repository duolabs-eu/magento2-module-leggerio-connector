<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Block\Adminhtml\System\Config;

use DuoLabs\LeggerioConnector\Model\CopyStore;
use DuoLabs\LeggerioConnector\Model\Diagnostics as DiagnosticsModel;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Origin delivery setup warnings and licence state on the module's configuration section (same as
 * bin/magento greenlight:status).
 */
class Diagnostics extends Field
{
    /**
     * @param Context $context
     * @param DiagnosticsModel $diagnostics
     * @param CopyStore $copyStore
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly DiagnosticsModel $diagnostics,
        private readonly CopyStore $copyStore,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritDoc
     */
    public function render(AbstractElement $element)
    {
        try {
            $warnings = $this->diagnostics->getWarnings();
            $application = $this->diagnostics->getApplication();
            $licence = $this->diagnostics->getLicence();
            $copies = $this->copyStore->stats();
        } catch (\Throwable $e) {
            $warnings = [(string)__('Cannot check the setup: %1', $e->getMessage())];
            $application = '';
            $licence = null;
            $copies = null;
        }

        $html = '<tr id="row_' . $this->escapeHtmlAttr($element->getHtmlId()) . '"><td colspan="4">';
        if ($application !== '') {
            $html .= '<p>' . $this->escapeHtml(__('Caching application: %1', $application)) . '</p>';
        }
        if ($licence !== null) {
            $text = $licence['active']
                ? __('Licence: active, valid until %1', (string)$licence['until'])
                : ($licence['until'] !== null
                    ? __('Licence: NOT ACTIVE (last lease valid until %1)', $licence['until'])
                    : __('Licence: NOT ACTIVE'));
            $html .= '<p><strong>' . $this->escapeHtml($text) . '</strong></p>';
        }
        if ($copies !== null) {
            $html .= '<p>' . $this->escapeHtml(__(
                'Optimized copies: %1 fresh, %2 stale, %3 expired (%4 KB compressed)',
                $copies['fresh'],
                $copies['stale'],
                $copies['expired'],
                (int)ceil($copies['bytes'] / 1024)
            )) . '</p>';
        }
        if ($warnings === []) {
            $html .= '<div class="message message-success success"><div>'
                . $this->escapeHtml(__('No setup problems found.')) . '</div></div>';
        }
        foreach ($warnings as $warning) {
            $html .= '<div class="message message-warning warning"><div>'
                . $this->escapeHtml($warning) . '</div></div>';
        }

        return $html . '</td></tr>';
    }
}
