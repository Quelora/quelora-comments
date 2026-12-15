<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Http\Access\IpRange;

/**
 * Whether an IP address is on the public internet, for the requests the plugin makes to an address an administrator
 * typed (PackDownload). Stricter than wp_http_validate_url(), which knows only IPv4's loopback and private ranges:
 *
 * - IPv4 (an IPv4-mapped IPv6 address included): every special-purpose range of RFC 6890 is refused, among them
 *   loopback, the private ranges, shared address space (100.64.0.0/10, carrier-grade NAT), link-local
 *   (169.254.0.0/16, where cloud hosts serve their metadata), benchmarking, documentation, multicast and reserved;
 * - IPv6: only global unicast (2000::/3) is accepted, so loopback (::1), unique local (fc00::/7), link-local
 *   (fe80::/10), multicast, NAT64 (64:ff9b::/96) and the IPv4-compatible forms are refused, and within it Teredo
 *   (2001::/32), 6to4 (2002::/16) and documentation (2001:db8::/32), which can reach IPv4 hosts or name none.
 */
final class PublicAddress
{
    /** IPv4 ranges that are not the public internet: network and prefix length. */
    private const IPV4_REFUSED = [
        ['0.0.0.0', 8],
        ['10.0.0.0', 8],
        ['100.64.0.0', 10],
        ['127.0.0.0', 8],
        ['169.254.0.0', 16],
        ['172.16.0.0', 12],
        ['192.0.0.0', 24],
        ['192.0.2.0', 24],
        ['192.88.99.0', 24],
        ['192.168.0.0', 16],
        ['198.18.0.0', 15],
        ['198.51.100.0', 24],
        ['203.0.113.0', 24],
        ['224.0.0.0', 4],
        ['240.0.0.0', 4],
    ];

    /** The IPv6 global unicast range. */
    private const IPV6_GLOBAL = ['2000::', 3];

    /** Ranges of global unicast IPv6 that reach IPv4 hosts or are for documentation. */
    private const IPV6_REFUSED = [
        ['2001::', 32],
        ['2001:db8::', 32],
        ['2002::', 16],
    ];

    /**
     * Whether the address (IPv6 with or without brackets) is a valid public address.
     */
    public static function is(string $address): bool
    {
        $packed = IpRange::packedAddress(trim($address, '[]'));
        if (null === $packed) {
            return false;
        }
        if (4 === strlen($packed)) {
            return !self::inAny($packed, self::IPV4_REFUSED);
        }

        return self::in($packed, ...self::IPV6_GLOBAL) && !self::inAny($packed, self::IPV6_REFUSED);
    }

    /**
     * @param list<array{0: string, 1: int}> $ranges
     */
    private static function inAny(string $packed, array $ranges): bool
    {
        foreach ($ranges as [$network, $prefix]) {
            if (self::in($packed, $network, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a packed address is in the range of the network and prefix length.
     */
    private static function in(string $packed, string $network, int $prefix): bool
    {
        $range = (string) inet_pton($network);
        if (strlen($range) !== strlen($packed)) {
            return false;
        }
        $bytes = intdiv($prefix, 8);
        if (0 !== strncmp($packed, $range, $bytes)) {
            return false;
        }
        $bits = $prefix % 8;
        if (0 === $bits) {
            return true;
        }
        $mask = (0xff << (8 - $bits)) & 0xff;

        return (ord($packed[$bytes]) & $mask) === (ord($range[$bytes]) & $mask);
    }
}
