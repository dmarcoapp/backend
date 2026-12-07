<?php

declare(strict_types=1);

namespace App\Service\Security;

/**
 * Whom a rate limit counts a request against. One IPv6 subscriber gets a
 * whole /64 and can take a new address for every request, so IPv6 addresses
 * count by their /64. An IPv4 address counts alone.
 */
final class ClientNetwork
{
    public static function key(?string $ip): string
    {
        if (null === $ip || false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip ?? 'unknown';
        }

        $packed = inet_pton($ip);
        if (false === $packed) {
            return $ip;
        }

        $network = inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8));

        return (false === $network ? $ip : $network).'/64';
    }
}
