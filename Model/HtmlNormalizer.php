<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Hash of a page's HTML without the values Magento renders anew on every render (0.9.0, parked copies).
 *
 * Why: a result of the service can arrive after the page was invalidated (cache cleaned by an import, site 11 on
 * 19.12.2026); the module then keeps it aside ("parked", ParkedCopies) and uses it only when the page, rendered again,
 * has the same content. The exact source hash never matches on Luma or Porto: two renders differ in the form key and
 * in random element ids (measured on the stand, 8 of 8 pages). This hash leaves out exactly those values and nothing
 * else: prices, stock, texts, URLs and every other byte count, so any other change gives another hash.
 *
 * Left out (tech lead's list, 19.12.2026):
 * - the value of every <input name="form_key" value="..."> (either attribute order);
 * - the value of "formKey": "..." in inline JSON (window.checkout of the mini cart);
 * - the "timestamp" (time() of the render) of a captcha block's config, the object whose "refreshUrl" is Magento's
 *   captcha/refresh/ route (window.checkout.captcha of the mini cart's login form, Magento_Captcha);
 * - random ids of Magento\Framework\View\Element\Html\Link ("id" + 8 letters/digits, Math\Random), and the names
 *   Magento\Framework\View\Helper\SecureHtmlRenderer makes for its inline scripts ("eventListener" / "listenedElement"
 *   + 10, "elem" + 8). Only tokens declared in the page the way Magento writes them are replaced (an
 *   id="idXXXXXXXX" attribute, "function eventListenerX", "var listenedElementXArray",
 *   "var elemXArray = document.querySelectorAll("), and only when the random part has a digit or a capital;
 *   each is replaced everywhere it occurs (the scripts refer to the ids) by a placeholder numbered in order of
 *   first appearance, so the structure still counts.
 */
class HtmlNormalizer
{
    private const FORM_KEY_INPUT = [
        '~(<input\b[^>]*?(?<![\w-])name=(["\'])form_key\2[^>]*?(?<![\w-])value=)(["\'])[^"\']*\3~i',
        '~(<input\b[^>]*?(?<![\w-])value=)(["\'])[^"\']*\2([^>]*?(?<![\w-])name=(["\'])form_key\4)~i',
    ];
    private const FORM_KEY_JSON = '~("formKey"\s*:\s*")[^"\\\\]*(")~';
    private const CAPTCHA_TIMESTAMP = '~("refreshUrl"\s*:\s*"[^"]*captcha\\\\?/refresh\\\\?/"[^{}]*?'
        . '"timestamp"\s*:\s*)\d+~';
    private const DECLARED_TOKENS = [
        // The random part (Math\Random: letters of both cases and digits) must have a digit or a capital, so a
        // real name such as id="identifier" or var elementList is never taken for one.
        '~(?<![\w-])id=(["\'])(id(?=[A-Za-z0-9]{0,7}[A-Z0-9])[A-Za-z0-9]{8})\1~',
        '~\bfunction\s+(eventListener(?=[A-Za-z0-9]{0,9}[A-Z0-9])[A-Za-z0-9]{10})\b~',
        '~\bvar\s+(listenedElement(?=[A-Za-z0-9]{0,9}[A-Z0-9])[A-Za-z0-9]{10})Array\b~',
        '~\bvar\s+(elem(?=[A-Za-z0-9]{0,7}[A-Z0-9])[A-Za-z0-9]{8})Array\s*=\s*document\.querySelectorAll\(~',
    ];

    /**
     * SHA-256 of the normalized HTML, or null when it cannot be computed (a regular expression failed, e.g. the
     * PCRE backtrack limit): such a page is never matched with a parked result.
     *
     * @param string $html
     * @return string|null
     */
    public static function hash(string $html): ?string // phpcs:ignore Magento2.Functions.StaticFunction
    {
        $normalized = self::normalize($html);

        return $normalized === null ? null : hash('sha256', $normalized);
    }

    /**
     * The HTML with the values above replaced.
     *
     * @param string $html
     * @return string|null Null when a regular expression failed
     */
    public static function normalize(string $html): ?string // phpcs:ignore Magento2.Functions.StaticFunction
    {
        foreach ([
            [self::FORM_KEY_INPUT[0], '$1$3form-key$3'],
            [self::FORM_KEY_INPUT[1], '$1$2form-key$2$3'],
            [self::FORM_KEY_JSON, '$1form-key$2'],
            [self::CAPTCHA_TIMESTAMP, '${1}0'],
        ] as [$pattern, $replacement]) {
            $html = preg_replace($pattern, $replacement, $html);
            if ($html === null) {
                return null;
            }
        }

        $tokens = [];
        foreach (self::DECLARED_TOKENS as $pattern) {
            $found = preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE);
            if ($found === false) {
                return null;
            }
            if ($found > 0) {
                $group = count($matches) - 1;
                foreach ($matches[$group] as [$token, $offset]) {
                    $tokens[$token] ??= $offset;
                }
            }
        }
        if ($tokens === []) {
            return $html;
        }
        // Order of first appearance in the page, whatever pattern found the token.
        $first = [];
        foreach (array_keys($tokens) as $token) {
            $first[$token] = strpos($html, $token);
        }
        asort($first);
        $replace = [];
        $n = 0;
        foreach (array_keys($first) as $token) {
            $replace[$token] = 'gl-rand-' . (++$n);
        }

        return strtr($html, $replace);
    }
}
