<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * The visitor a new page is counted for (per-client share of the new-page limit, NewPageGuard).
 *
 * The address is Magento's RemoteAddress (REMOTE_ADDR, or the shop's configured alternative headers and trusted
 * proxies). When that address is a private or loopback one, the request came through a proxy on the shop's own
 * network (Varnish, an nginx TLS terminator) and every visitor would share it, so X-Forwarded-For is read from the
 * right: each proxy appends the address it received the request from, and the first public address from the right
 * is the one the shop's own proxies saw, which a visitor cannot forge (entries further left can be anything). When
 * there is none (only private addresses: an internal network), the RemoteAddress value is used.
 *
 * IPv6 addresses count per /64 network: one connection usually owns a whole /64 and could change its address per
 * request. An IPv4-mapped IPv6 address (::ffff:203.0.113.7, a dual-stack socket) is the IPv4 address itself.
 * Carrier-grade NAT addresses (100.64.0.0/10, RFC 6598) count as non-public like the private ranges: a proxy of the
 * shop's provider may use them.
 *
 * Limitation: a proxy on the shop's own network that does not append to X-Forwarded-For leaves only private
 * addresses; every visitor then has the proxy's address and in practice only the store limit applies.
 */
class ClientAddress
{
    private const FORWARDED_FOR = 'X-Forwarded-For';

    /**
     * @param RemoteAddress $remoteAddress
     * @param HttpRequest $request
     */
    public function __construct(
        private readonly RemoteAddress $remoteAddress,
        private readonly HttpRequest $request
    ) {
    }

    /**
     * Key of the current visitor; null when no address is known (nothing is counted per client then).
     *
     * @return string|null
     */
    public function key(): ?string
    {
        try {
            $remote = $this->remoteAddress->getRemoteAddress();
            $forwarded = $this->request->getHeader(self::FORWARDED_FOR);
        } catch (\Throwable) {
            return null;
        }

        return self::resolve(
            is_string($remote) ? $remote : null,
            is_string($forwarded) ? $forwarded : null
        );
    }

    /**
     * Client key of a request from REMOTE_ADDR and, behind a local proxy, X-Forwarded-For.
     *
     * @param string|null $remote Address from RemoteAddress
     * @param string|null $forwardedFor X-Forwarded-For header
     * @return string|null
     */
    public static function resolve( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        ?string $remote,
        ?string $forwardedFor
    ): ?string {
        $remote = self::normalize($remote !== null ? trim($remote) : '');
        if (filter_var($remote, FILTER_VALIDATE_IP) === false) {
            $remote = '';
        }
        $client = $remote;
        if (($remote === '' || !self::isPublic($remote)) && $forwardedFor !== null) {
            foreach (array_reverse(explode(',', $forwardedFor)) as $hop) {
                $hop = self::normalize(trim($hop));
                if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                    // Garbage left of this point is the visitor's own text.
                    break;
                }
                if (self::isPublic($hop)) {
                    $client = $hop;
                    break;
                }
            }
        }

        return $client === '' ? null : self::network($client);
    }

    /**
     * ::ffff:a.b.c.d (IPv4-mapped IPv6, any spelling) becomes a.b.c.d; anything else is returned as is.
     *
     * @param string $ip
     * @return string
     */
    private static function normalize( // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
        string $ip
    ): string {
        if (!str_contains($ip, ':') || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed !== false
            && strlen($packed) === 16
            && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
        ) {
            $v4 = inet_ntop(substr($packed, 12));

            return $v4 !== false ? $v4 : $ip;
        }

        return $ip;
    }

    /**
     * Whether the IP address is public (not private, reserved or carrier-grade NAT 100.64.0.0/10).
     *
     * @param string $ip
     * @return bool
     */
    private static function isPublic(string $ip): bool // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? inet_pton($ip) : false;

        // 100.64.0.0/10: first octet 100, second 64-127.
        return !($packed !== false && ord($packed[0]) === 100 && (ord($packed[1]) & 0xC0) === 0x40);
    }

    /**
     * IPv4 as is, IPv6 as its /64 prefix.
     *
     * @param string $ip
     * @return string
     */
    private static function network(string $ip): string // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }
        $packed = inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        return bin2hex(substr($packed, 0, 8)) . '::/64';
    }
}
