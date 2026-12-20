<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * VCL snippet for Varnish: separate mobile and desktop copies (X-GL-Device) and, since 0.4.0, separate objects
 * for the split test's holdout group and for requests with an "off" cookie (X-GL-Variant).
 *
 * Since 0.8.2 also feedback for the module's own requests (VarnishWarmKey): a request whose X-GL-Warm holds the
 * per-install key is passed to Magento uncached (return (pass): its answer is never stored) with the marker
 * X-GL-Warm-Req, and only such a request gets X-GL-Ref / X-GL-Submit back. Two parts: vcl_recv (key check) and
 * vcl_deliver (no request without the marker ever sees the feedback headers). Varnish is refilled with the optimized
 * page by a plain request without key (VarnishPrimer, after the purge of a page with a new copy).
 */
class VarnishVcl
{
    /**
     * @param Config $config
     */
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Lines for the start of "sub vcl_recv". No change to vcl_hash is needed: the module answers with
     * "Vary: X-GL-Device, X-GL-Variant" and Varnish keeps one object per value. Both headers are always set
     * here, so a client cannot choose them; X-GL-Variant has three values only ("o", "h", "off").
     *
     * The off cookie names are part of the snippet: after changing "Original Page for Requests with Cookies"
     * the snippet must be installed again.
     *
     * @return string
     */
    public function getSnippet(): string
    {
        $pattern = DeviceDetector::REGEX;
        $cookie = RumScript::COOKIE;
        $lines = [
            'set req.http.X-GL-Device = "desktop";',
            "if (req.http.User-Agent ~ \"(?i){$pattern}\") {",
            '    set req.http.X-GL-Device = "mobile";',
            '}',
            'set req.http.X-GL-Variant = "o";',
            "if (req.http.Cookie ~ \"(^|;\\s*){$cookie}=h(;|$)\") {",
            '    set req.http.X-GL-Variant = "h";',
            '}',
        ];
        $names = $this->offCookies();
        if ($names !== []) {
            $alternatives = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
            $lines[] = "if (req.http.Cookie ~ \"(^|;\\s*)({$alternatives})=\") {";
            $lines[] = '    set req.http.X-GL-Variant = "off";';
            $lines[] = '}';
        }
        // 0.9.1: speed-test services always get the copy; last, so it wins over the group and the off cookies.
        $lines[] = 'if (req.http.User-Agent ~ "(?i)' . SpeedTestAgent::vclPattern() . '") {';
        $lines[] = '    set req.http.X-GL-Variant = "o";';
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * Lines for vcl_recv right after getSnippet() (0.8.2). The marker X-GL-Warm-Req is removed from every request
     * first, so a client cannot send it through Varnish. A GET / HEAD with the right key keeps X-GL-Warm (Magento
     * checks it again, in constant time, with the X-GL-Token), gets the marker and is passed: its answer is never
     * stored. Every other request loses X-GL-Warm. Here the key is a plain VCL string compare of 48 random hex
     * characters; a wrong guess only gets the normal page.
     *
     * @param string $warmKey VarnishWarmKey::ensure()
     * @return string
     */
    public function getWarmRecvSnippet(string $warmKey): string
    {
        if (preg_match('/^[a-f0-9]{48}$/', $warmKey) !== 1) {
            throw new \InvalidArgumentException('Invalid warm key.');
        }
        $header = VarnishWarmKey::HEADER;
        $marker = VarnishWarmKey::MARKER_HEADER;

        return implode("\n", [
            "unset req.http.{$marker};",
            "if (req.http.{$header} == \"{$warmKey}\" && (req.method == \"GET\" || req.method == \"HEAD\")) {",
            "    set req.http.{$marker} = \"1\";",
            '    return (pass);',
            '}',
            "unset req.http.{$header};",
        ]);
    }

    /**
     * Lines for the start of "sub vcl_deliver" that remove the feedback headers from other answers.
     *
     * Lines for the start of "sub vcl_deliver" (0.8.2): only the passed keyed request (marker) gets the feedback
     * headers; any other answer loses them, whatever the backend or a stored object holds.
     *
     * @return string
     */
    public function getDeliverSnippet(): string
    {
        $marker = VarnishWarmKey::MARKER_HEADER;
        $lines = ["if (!req.http.{$marker}) {"];
        foreach (self::feedbackHeaders() as $name) {
            $lines[] = "    unset resp.http.{$name};";
        }
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /**
     * Names of the feedback headers only the module's own request may receive.
     *
     * @return string[]
     */
    public static function feedbackHeaders(): array // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        return [OriginDelivery::HEADER_REF, OriginDelivery::HEADER_SUBMIT];
    }

    /**
     * Configured off cookie names (none when the setting cannot be read).
     *
     * @return string[]
     */
    private function offCookies(): array
    {
        try {
            return $this->config->getOffCookies();
        } catch (\Throwable) {
            return [];
        }
    }
}
