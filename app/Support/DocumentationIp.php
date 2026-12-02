<?php

namespace App\Support;

/**
 * IPv4 ranges reserved for documentation by RFC 5737. Every demo, test and simulated
 * address comes from these, so no real host is ever named in the system's data.
 */
final class DocumentationIp
{
    public const RANGES = ['192.0.2.', '198.51.100.', '203.0.113.'];

    public static function random(): string
    {
        return self::RANGES[array_rand(self::RANGES)].random_int(1, 254);
    }

    public static function contains(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        foreach (self::RANGES as $prefix) {
            if (str_starts_with($ip, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
