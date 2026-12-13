<?php

declare(strict_types=1);

namespace IndianOpinion\WcProductCopy\Security;

/**
 * Refuses a provider base URL on a loopback, private, link-local or other
 * special-purpose address, literal or resolved, so the API key is never sent
 * to an internal service. A self-hosted model on the same machine or LAN
 * needs the explicit opt-in: the PRODUCT_COPY_ALLOW_LOCAL_BASE_URL constant
 * or the product_copy_allow_local_base_url filter.
 */
final class HostGuard
{
    public const CONSTANT = 'PRODUCT_COPY_ALLOW_LOCAL_BASE_URL';
    public const FILTER = 'product_copy_allow_local_base_url';

    /**
     * Ranges refused beyond PHP's private and reserved flags.
     *
     * @var list<string>
     */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /** @var (\Closure(string): list<string>)|null */
    private static ?\Closure $resolver = null;

    /**
     * Replace the resolver (tests). Null restores DNS.
     *
     * @param (callable(string): list<string>)|null $resolver
     */
    public static function setResolver(?callable $resolver): void
    {
        self::$resolver = $resolver === null ? null : \Closure::fromCallable($resolver);
    }

    public static function localAllowed(): bool
    {
        $allowed = defined(self::CONSTANT) && (bool) constant(self::CONSTANT);

        return (bool) apply_filters(self::FILTER, $allowed);
    }

    /**
     * Empty string when the URL's host may receive the API key, otherwise
     * the reason. With $resolve false only the literal host is judged (a
     * local name or an IP address), with no DNS lookup. A host that does
     * not resolve right now is left to fail as a transport error.
     */
    public static function problem(string $url, bool $resolve = true): string
    {
        if (self::localAllowed()) {
            return '';
        }
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'the URL has no host';
        }
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'the host is a local name';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            $addresses = $resolve ? self::resolve($host) : [];
        }
        foreach ($addresses as $ip) {
            if (!self::isPublic($ip)) {
                return 'the host is or resolves to a private, loopback or reserved address';
            }
        }

        return '';
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $embedded = self::embeddedIpv4($ip);
        if ($embedded !== null) {
            return self::isPublic($embedded);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        foreach (self::BLOCKED as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $v4 = gethostbynamel($host);
        $out = $v4 === false ? [] : $v4;
        if (function_exists('dns_get_record')) {
            $records = dns_get_record($host, DNS_AAAA);
            foreach (is_array($records) ? $records : [] as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $out[] = $record['ipv6'];
                }
            }
        }

        return $out;
    }

    /**
     * The IPv4 address carried by an IPv4-mapped, IPv4-compatible, NAT64 or
     * 6to4 IPv6 address, or null.
     */
    private static function embeddedIpv4(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        $bin = inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return null;
        }
        $v4 = null;
        if (self::inCidr($ip, '::ffff:0:0/96') || self::inCidr($ip, '64:ff9b::/96') || self::inCidr($ip, '64:ff9b:1::/48')) {
            $v4 = substr($bin, 12, 4);
        } elseif (self::inCidr($ip, '::/96') && substr($bin, 12, 4) !== "\0\0\0\0" && substr($bin, 12, 4) !== "\0\0\0\1") {
            $v4 = substr($bin, 12, 4);
        } elseif (self::inCidr($ip, '2002::/16')) {
            $v4 = substr($bin, 2, 4);
        }
        if ($v4 === null) {
            return null;
        }
        $text = inet_ntop($v4);

        return $text === false ? null : $text;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $ipBin = inet_pton($ip);
        $netBin = inet_pton($net);
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
