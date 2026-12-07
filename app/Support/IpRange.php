<?php

namespace App\Support;

/**
 * IPv4 and IPv6 ranges in CIDR form, for the whitelist (FR-4).
 *
 * Addresses are compared as packed bytes from inet_pton, never as strings, so
 * "2001:db8::1" and "2001:0db8:0:0::1" are the same host and "192.0.2.1" can
 * never match "192.0.2.10" by prefix.
 */
final class IpRange
{
    /**
     * Null when the text is not a valid address or range. A bare address is /32 or /128.
     *
     * @return array{version: int, prefix: int, network: string, cidr: string}|null
     */
    public static function parse(string $cidr): ?array
    {
        $parts = explode('/', $cidr);
        if (count($parts) > 2) {
            return null;
        }

        $packed = self::pack($parts[0]);
        if ($packed === null) {
            return null;
        }

        $bits = strlen($packed) * 8;
        if (count($parts) === 1) {
            $prefix = $bits;
        } elseif (ctype_digit($parts[1]) && strlen($parts[1]) <= 3 && (int) $parts[1] <= $bits) {
            $prefix = (int) $parts[1];
        } else {
            return null;
        }

        // Clear the host bits, so 203.0.113.7/24 is stored and shown as 203.0.113.0/24.
        $network = $packed & self::mask($prefix, strlen($packed));

        return [
            'version' => $bits === 32 ? 4 : 6,
            'prefix' => $prefix,
            'network' => $network,
            'cidr' => inet_ntop($network).'/'.$prefix,
        ];
    }

    /** The shortest usual spelling of a valid address; an IPv4 address written as IPv6 (::ffff:a.b.c.d) becomes IPv4. */
    public static function canonical(string $ip): string
    {
        $packed = inet_pton($ip);
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed);
    }

    /** True when $ip lies inside $cidr. Invalid input on either side is never a match. */
    public static function contains(string $cidr, string $ip): bool
    {
        $range = self::parse($cidr);
        $packed = self::pack($ip);

        // Different lengths means IPv4 against IPv6: never a match.
        if ($range === null || $packed === null || strlen($packed) !== strlen($range['network'])) {
            return false;
        }

        return ($packed & self::mask($range['prefix'], strlen($packed))) === $range['network'];
    }

    /** Prefix length of a valid range (a bare address counts as /32 or /128). */
    public static function prefixLength(string $cidr): int
    {
        $range = self::parse($cidr) ?? throw new \InvalidArgumentException('Not a valid IP address or range.');

        return $range['prefix'];
    }

    /** Packed bytes (4 or 16) of a plain address, or null. */
    private static function pack(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = @inet_pton($ip);

        return $packed === false ? null : $packed;
    }

    private static function mask(int $prefix, int $bytes): string
    {
        $mask = str_repeat("\xff", intdiv($prefix, 8));
        if ($prefix % 8 !== 0) {
            $mask .= chr((0xFF << (8 - $prefix % 8)) & 0xFF);
        }

        return str_pad($mask, $bytes, "\x00");
    }
}
