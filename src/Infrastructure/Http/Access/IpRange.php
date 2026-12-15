<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Access;

/**
 * An IPv4 or IPv6 address, or a CIDR range of either, as the block list stores it (decision D140).
 *
 * Parsing validates and normalises: an address takes its canonical text (`inet_ntop`: IPv6 compressed and lowercase),
 * a range keeps only its network bits (`203.0.113.7/24` becomes `203.0.113.0/24`), a range of one address is that
 * address, and an IPv4-mapped IPv6 address (`::ffff:203.0.113.7`, how a dual-stack server may report an IPv4 client)
 * is the IPv4 address, so a client matches whichever way its address arrives. Ranges wider than /8 (IPv4) or /16
 * (IPv6) are refused: they would block a large part of the internet by mistake.
 *
 * @immutable
 */
final class IpRange
{
    /** The widest IPv4 range accepted. */
    public const MIN_PREFIX_V4 = 8;

    /** The widest IPv6 range accepted. */
    public const MIN_PREFIX_V6 = 16;

    /** The first 12 bytes of an IPv4-mapped IPv6 address. */
    private const MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * @param string $network The network address, packed (4 or 16 bytes), host bits cleared.
     * @param int    $prefix  Network bits: 32 or 128 for a single address.
     */
    private function __construct(private string $network, private int $prefix)
    {
    }

    /**
     * The range a text names, or null when it is not an address or CIDR range this list accepts.
     */
    public static function parse(string $text): ?self
    {
        $text = trim($text);
        $prefix = null;
        if (str_contains($text, '/')) {
            [$text, $bits] = explode('/', $text, 2);
            if (1 !== preg_match('/^\d{1,3}$/', $bits)) {
                return null;
            }
            $prefix = (int) $bits;
        }
        $packed = self::pack($text);
        if (null === $packed) {
            return null;
        }
        $length = strlen($packed) * 8;
        if (16 === strlen($packed) && str_starts_with($packed, self::MAPPED)) {
            // An IPv4-mapped range is the IPv4 range: its prefix counts from the 97th bit.
            if (null !== $prefix && $prefix < 96) {
                return null;
            }
            $packed = substr($packed, 12);
            $prefix = null === $prefix ? null : $prefix - 96;
            $length = 32;
        }
        $prefix ??= $length;
        $minimum = 32 === $length ? self::MIN_PREFIX_V4 : self::MIN_PREFIX_V6;
        if ($prefix < $minimum || $prefix > $length) {
            return null;
        }

        return new self(self::mask($packed, $prefix), $prefix);
    }

    /**
     * The packed form of a client address (4 bytes for IPv4, an IPv4-mapped IPv6 address included; 16 for IPv6), or
     * null when it is not a valid address.
     */
    public static function packedAddress(string $address): ?string
    {
        $packed = self::pack(trim($address));
        if (null !== $packed && 16 === strlen($packed) && str_starts_with($packed, self::MAPPED)) {
            return substr($packed, 12);
        }

        return $packed;
    }

    /**
     * Whether the client address is in the range. Addresses of the other family never are.
     */
    public function contains(string $address): bool
    {
        $packed = self::packedAddress($address);

        return null !== $packed && $this->containsPacked($packed);
    }

    /**
     * Whether every address of another range is in this one.
     */
    public function covers(self $other): bool
    {
        return $this->prefix <= $other->prefix && $this->containsPacked($other->network);
    }

    /**
     * contains() for an address already packed with packedAddress().
     */
    public function containsPacked(string $packed): bool
    {
        return strlen($packed) === strlen($this->network) && self::mask($packed, $this->prefix) === $this->network;
    }

    /**
     * The canonical text: the address alone for a single address, otherwise `network/prefix`.
     */
    public function canonical(): string
    {
        $address = (string) inet_ntop($this->network);

        return $this->prefix === strlen($this->network) * 8 ? $address : $address . '/' . $this->prefix;
    }

    /**
     * Whether the range is IPv6.
     */
    public function isIpv6(): bool
    {
        return 16 === strlen($this->network);
    }

    /**
     * The packed form of an address text, or null.
     */
    private static function pack(string $address): ?string
    {
        if (false === filter_var($address, FILTER_VALIDATE_IP)) {
            return null;
        }
        $packed = inet_pton($address);

        return false === $packed ? null : $packed;
    }

    /**
     * The packed address with every bit after the prefix cleared.
     */
    private static function mask(string $packed, int $prefix): string
    {
        $masked = '';
        $length = strlen($packed);
        for ($index = 0; $index < $length; ++$index) {
            $bits = max(0, min(8, $prefix - $index * 8));
            $masked .= chr(ord($packed[$index]) & ((0xff << (8 - $bits)) & 0xff));
        }

        return $masked;
    }
}
