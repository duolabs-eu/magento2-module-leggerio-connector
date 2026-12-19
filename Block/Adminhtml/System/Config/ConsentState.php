<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Block\Adminhtml\System\Config;

use DuoLabs\LeggerioConnector\Model\ConsentSync;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Consent in effect on the module's configuration section (0.8.0): where and when it was last changed (this admin
 * or the Leggerio panel) and whether the service reports it. Read from the local copy, which
 * opening the section has just synced (ConsentSyncObserver). Everything from the service is escaped.
 */
class ConsentState extends Field
{
    /**
     * @param Context $context
     * @param ConsentSync $consentSync
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly ConsentSync $consentSync,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritDoc
     */
    public function render(AbstractElement $element)
    {
        $html = '<tr id="row_' . $this->escapeHtmlAttr($element->getHtmlId()) . '"><td colspan="4">';
        try {
            // Values the form shows: on save only the fields the admin changed count (ConsentSync::onAdminSave()).
            $html .= '<input type="hidden" name="' . ConsentSync::SHOWN_PARAM . '" value="'
                . $this->escapeHtmlAttr($this->consentSync->shownValue()) . '"/>';
        } catch (\Throwable) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- hidden field is optional
            // Without it the save compares with the recorded state.
        }
        foreach ($this->lines() as $line) {
            $html .= '<p>' . $this->escapeHtml($line) . '</p>';
        }

        return $html . '</td></tr>';
    }

    /**
     * Lines describing the consent state: values, who changed them last and whether the service agrees.
     *
     * @return string[] Plain text lines (escaped by render())
     */
    public function lines(): array
    {
        try {
            $state = $this->consentSync->state();
        } catch (\Throwable $e) {
            return [(string)__('Cannot read the consent state: %1', $e->getMessage())];
        }
        $lines = [(string)__(
            'Field data (real visitors): %1. Lab measurements: %2.',
            $state['rum'] ? __('on') : __('off'),
            $state['measure'] ? __('on') : __('off')
        )];
        $at = $state['at'] !== null ? $this->formatUtc($state['at']) : null;
        if ($state['changedHere']) {
            $lines[] = (string)__(
                'Changed here, not saved through this page yet: it is sent to the service with the next sync.'
            );
        } elseif ($at === null) {
            $lines[] = (string)__(
                // phpcs:ignore Generic.Files.LineLength -- one literal, so the i18n collector finds it
                'Not chosen yet: both stay off until the client switches them on here or on the site page of the Leggerio dashboard.'
            );
        } elseif ($state['source'] === ConsentSync::SOURCE_PANEL) {
            // The service's `by` (user:<id>:<role>) is not shown: it names no person the admin could recognise.
            $lines[] = (string)__('Changed in the Leggerio panel on %1.', $at);
        } else {
            $lines[] = (string)__('Changed in the Magento admin on %1.', $at);
        }
        if ($state['service'] === ConsentSync::SERVICE_UNSUPPORTED) {
            $lines[] = (string)__(
                // phpcs:ignore Generic.Files.LineLength -- one literal, so the i18n collector finds it
                'The Leggerio service does not report consent yet (older version): the settings here apply to this shop only.'
            );
        } elseif ($state['service'] === ConsentSync::SERVICE_UNREACHABLE) {
            $lines[] = (string)__(
                'The Leggerio service could not be reached at the last check; the settings here apply until it answers.'
            );
        }

        return $lines;
    }

    /**
     * Format an ISO 8601 time as "Y-m-d H:i UTC" (unchanged if it cannot be parsed).
     *
     * @param string $iso
     * @return string
     */
    private function formatUtc(string $iso): string
    {
        $time = strtotime($iso);

        return $time === false ? $iso : gmdate('Y-m-d H:i', $time) . ' UTC';
    }
}
