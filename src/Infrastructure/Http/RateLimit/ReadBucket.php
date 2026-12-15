<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Http\Access\IpRange;

/**
 * The rate events bucket of an address's comment list reads (decision D140): `read:` and, in hexadecimal, the packed
 * IPv4 address (8 digits, IPv4-mapped IPv6 included) or the /64 network of an IPv6 address (16 digits). One IPv6
 * client usually holds a whole /64, so counting per address would let it read 2^64 times the limit. Unlike the
 * hashed buckets of D88, the address can be read back, so the counts per address can be listed (ReadCounts) and an
 * address blocked from that list: an IPv6 bucket reads back as its `/64` range, which the block list takes as it is.
 * The rows are personal data and are kept only for the read counts' retention (RateEventPrune).
 *
 * Buckets of 32 digits (one IPv6 address) were written before the /64 rule; they still read back until they expire.
 *
 * A hashed bucket is 64 lowercase hexadecimal digits, so it never starts with the prefix.
 */
final class ReadBucket
{
    /** The prefix of every read bucket, and of the LIKE pattern that finds them. */
    public const PREFIX = 'read:';

    /** The bits of an IPv6 address one bucket counts. */
    public const IPV6_PREFIX = 64;

    /**
     * The bucket of a client address, or null when it is not a valid address.
     */
    public static function of(string $address): ?string
    {
        $packed = IpRange::packedAddress($address);
        if (null === $packed) {
            return null;
        }

        if (16 === strlen($packed)) {
            $packed = substr($packed, 0, intdiv(self::IPV6_PREFIX, 8));
        }

        return self::PREFIX . bin2hex($packed);
    }

    /**
     * The address or range a bucket counts (`2001:db8::/64` for an IPv6 bucket), or null when it is not a read
     * bucket.
     */
    public static function address(string $bucket): ?string
    {
        if (1 !== preg_match('/^read:([0-9a-f]{8}|[0-9a-f]{16}|[0-9a-f]{32})$/D', $bucket, $match)) {
            return null;
        }
        $packed = (string) hex2bin($match[1]);
        $network = 8 === strlen($packed);
        $address = inet_ntop($network ? str_pad($packed, 16, "\0") : $packed);
        if (false === $address) {
            return null;
        }

        return $network ? $address . '/' . self::IPV6_PREFIX : $address;
    }
}
