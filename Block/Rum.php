<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Block;

use DuoLabs\LeggerioConnector\Model\Config;
use DuoLabs\LeggerioConnector\Model\ConsentGate;
use DuoLabs\LeggerioConnector\Model\PageClassifier;
use DuoLabs\LeggerioConnector\Model\RequestVariant;
use DuoLabs\LeggerioConnector\Model\RumScript;
use DuoLabs\LeggerioConnector\Model\VarnishPurger;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Element\Context;

/**
 * Renders the field data / split test script on storefront pages:
 *
 *   <script data-gl-rum="original" data-gl-skip data-gl-endpoint="<service>/__gl/rum" data-gl-type="product"
 *           data-gl-holdout="10" data-gl-sample="100">…</script>
 *
 * The output is part of the cached page (page cache, Varnish, the optimized copy), so it depends only on the
 * configuration and the page type. The script text never changes; its CSP hash is added by
 * Csp\ServiceHostCollector, which is why the tag is not rendered through SecureHtmlRenderer (that adds a nonce
 * under a strict CSP, and a nonce cannot survive the page cache or the optimized copy).
 *
 * data-gl-holdout is 0 (no split test) unless the split test is on and can run here: origin delivery, and behind
 * Varnish only when the request carries X-GL-Variant (VCL snippet of 0.4.0). While the split test runs every
 * session is measured (data-gl-sample 100): sessions per group are the denominator of the conversion rate.
 *
 * With DuoLabs_CookieConsent and its "rum" integration on (ConsentGate), the tag starts with
 * type="text/plain" data-consent-category="analytics": the browser does not run it, and the consent script runs
 * an identical copy (same attributes and text, so the same CSP hash) once the visitor consents to analytics.
 * gl_exp and sessionStorage gl_rum are then written only after consent.
 * Without that gate and with "Field Data Only After Analytics Consent" (default yes, 0.8.4) the tag carries
 * data-gl-wait="analytics": the same script text starts only when window.leggerioConsent.analytics is true or the
 * event "leggerio:consent" arrives with detail.analytics true (any consent banner can send it).
 */
class Rum extends AbstractBlock
{
    public const ENDPOINT_PATH = '/__gl/rum';

    /**
     * @param Context $context
     * @param Config $config
     * @param RumScript $rumScript
     * @param RequestVariant $requestVariant
     * @param VarnishPurger $varnishPurger
     * @param ConsentGate $consentGate
     * @param array<string,mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly RumScript $rumScript,
        private readonly RequestVariant $requestVariant,
        private readonly VarnishPurger $varnishPurger,
        private readonly ConsentGate $consentGate,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Attributes of the RUM script tag, or null when field data collection is not active.
     *
     * @return array<string, string>|null Attributes of the script tag; null when nothing is rendered
     */
    public function getAttributes(): ?array
    {
        if (!$this->config->isRumActive()) {
            return null;
        }
        $holdout = $this->isExperimentRunning() ? $this->config->getHoldoutPercent() : 0;
        $category = $this->consentGate->category();
        $consent = $category === null ? [] : ['type' => 'text/plain', 'data-consent-category' => $category];
        // Without DuoLabs_CookieConsent: the script itself waits for the "leggerio:consent" event (0.8.4).
        if ($category === null && $this->config->isRumWaitForConsent()) {
            $consent['data-gl-wait'] = ConsentGate::CATEGORY;
        }

        return $consent + [
            'data-gl-rum' => 'original',
            'data-gl-skip' => '',
            'data-gl-endpoint' => $this->config->getServiceUrl() . self::ENDPOINT_PATH,
            'data-gl-type' => $this->pageType(),
            'data-gl-holdout' => (string)$holdout,
            'data-gl-sample' => (string)($holdout > 0 ? 100 : $this->config->getRumSample()),
        ];
    }

    /**
     * Whether the split test runs for this request (on, origin delivery active and Varnish passes the variant).
     *
     * @return bool
     */
    public function isExperimentRunning(): bool
    {
        if (!$this->config->isExperimentEnabled() || !$this->config->isOriginActive()) {
            return false;
        }

        return !$this->varnishPurger->isVarnish() || $this->requestVariant->varnishHeader() !== null;
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml(): string
    {
        try {
            $attributes = $this->getAttributes();
        } catch (\Throwable $e) {
            $this->_logger->error('Leggerio: field data script not rendered: ' . $e->getMessage());

            return '';
        }
        if ($attributes === null) {
            return '';
        }
        $html = '<script';
        foreach ($attributes as $name => $value) {
            $html .= $value === '' && $name === 'data-gl-skip'
                ? ' ' . $name
                : ' ' . $name . '="' . $this->_escaper->escapeHtmlAttr($value) . '"';
        }

        return $html . '>' . $this->rumScript->source() . '</script>';
    }

    /**
     * Page type of the current request (home, product, category, ...).
     *
     * @return string
     */
    private function pageType(): string
    {
        try {
            $action = (string)$this->getRequest()->getFullActionName();
        } catch (\Throwable) {
            $action = '';
        }

        return PageClassifier::pageType($action);
    }
}
