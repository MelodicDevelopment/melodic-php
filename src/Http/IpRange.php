<?php

declare(strict_types=1);

namespace Melodic\Http;

/**
 * IP address and CIDR range matching (IPv4 and IPv6) for trusted proxies.
 *
 * @internal
 */
final class IpRange
{
    /** @param string[] $ranges */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::matches($ip, trim($range))) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $ip, string $range): bool
    {
        [$network, $prefix] = array_pad(explode('/', $range, 2), 2, null);
        $address = @inet_pton($ip);
        $base = @inet_pton((string) $network);

        // Different lengths: an IPv4 address against an IPv6 range or the reverse.
        if ($address === false || $base === false || strlen($address) !== strlen($base)) {
            return false;
        }

        $length = strlen($base) * 8;

        if ($prefix === null) {
            return $address === $base;
        }

        if (!ctype_digit($prefix) || (int) $prefix > $length) {
            return false;
        }

        $bytes = intdiv((int) $prefix, 8);
        $bits = (int) $prefix % 8;

        if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }

        if ($bits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $bits)) & 0xff;

        return (ord($address[$bytes]) & $mask) === (ord($base[$bytes]) & $mask);
    }

    /** "203.0.113.7:4711" and "[2001:db8::1]:443" (some proxies add the port) → the address. */
    public static function stripPort(string $address): string
    {
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $address, $m) === 1
            || preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $address, $m) === 1
        ) {
            return $m[1];
        }

        return $address;
    }
}
