<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\Access;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\Access\IpRange;

/**
 * Covers the block list's addresses and ranges (decision D140): validation, canonical forms, IPv4-mapped IPv6
 * addresses and matching on the network bits, for IPv4 and IPv6.
 */
final class IpRangeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function validValues(): array
    {
        return [
            'IPv4 address' => ['203.0.113.7', '203.0.113.7'],
            'IPv4 address with spaces' => ['  203.0.113.7 ', '203.0.113.7'],
            'IPv4 /32 is the address' => ['203.0.113.7/32', '203.0.113.7'],
            'IPv4 range' => ['203.0.113.0/24', '203.0.113.0/24'],
            'IPv4 host bits cleared' => ['203.0.113.77/24', '203.0.113.0/24'],
            'IPv4 widest' => ['10.1.2.3/8', '10.0.0.0/8'],
            'IPv4 odd prefix' => ['198.51.100.200/27', '198.51.100.192/27'],
            'IPv6 address compressed' => ['2001:0DB8:0000:0000:0000:0000:0000:0001', '2001:db8::1'],
            'IPv6 /128 is the address' => ['2001:db8::1/128', '2001:db8::1'],
            'IPv6 range' => ['2001:db8:abcd:12::/64', '2001:db8:abcd:12::/64'],
            'IPv6 host bits cleared' => ['2001:db8:abcd:12:ffff::1/48', '2001:db8:abcd::/48'],
            'IPv6 widest' => ['2001:db8::/16', '2001::/16'],
            'IPv4-mapped address' => ['::ffff:203.0.113.7', '203.0.113.7'],
            'IPv4-mapped range' => ['::ffff:203.0.113.0/120', '203.0.113.0/24'],
        ];
    }

    /**
     * @dataProvider validValues
     */
    public function testValidValuesAreStoredCanonical(string $value, string $canonical): void
    {
        $range = IpRange::parse($value);

        self::assertNotNull($range);
        self::assertSame($canonical, $range->canonical());
        self::assertSame($canonical, IpRange::parse($canonical)?->canonical(), 'The canonical form parses to itself.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidValues(): array
    {
        return [
            'empty' => [''],
            'text' => ['example.com'],
            'IPv4 out of range' => ['203.0.113.256'],
            'IPv4 short' => ['203.0.113'],
            'IPv4 prefix too long' => ['203.0.113.0/33'],
            'IPv4 prefix too wide' => ['10.0.0.0/7'],
            'IPv4 everything' => ['0.0.0.0/0'],
            'IPv6 prefix too long' => ['2001:db8::/129'],
            'IPv6 prefix too wide' => ['2001:db8::/15'],
            'IPv6 zone' => ['fe80::1%eth0'],
            'prefix not a number' => ['203.0.113.0/x'],
            'negative prefix' => ['203.0.113.0/-1'],
            'two prefixes' => ['203.0.113.0/24/8'],
            'empty prefix' => ['203.0.113.0/'],
            'IPv4-mapped prefix below 96' => ['::ffff:203.0.113.0/95'],
            'markup' => ['<script>'],
        ];
    }

    /**
     * @dataProvider invalidValues
     */
    public function testInvalidValuesAreRefused(string $value): void
    {
        self::assertNull(IpRange::parse($value));
    }

    public function testAnIpv4RangeMatchesItsAddressesOnly(): void
    {
        $range = IpRange::parse('198.51.100.192/27');
        self::assertNotNull($range);

        self::assertTrue($range->contains('198.51.100.192'));
        self::assertTrue($range->contains('198.51.100.223'));
        self::assertTrue($range->contains('::ffff:198.51.100.200'), 'An IPv4-mapped client address matches.');
        self::assertFalse($range->contains('198.51.100.191'));
        self::assertFalse($range->contains('198.51.100.224'));
        self::assertFalse($range->contains('2001:db8::1'), 'Another family never matches.');
        self::assertFalse($range->contains(''));
        self::assertFalse($range->contains('not an address'));
        self::assertFalse($range->isIpv6());
    }

    public function testAnIpv6RangeMatchesItsAddressesOnly(): void
    {
        $range = IpRange::parse('2001:db8:abcd:12::/64');
        self::assertNotNull($range);

        self::assertTrue($range->contains('2001:db8:abcd:12::1'));
        self::assertTrue($range->contains('2001:DB8:ABCD:12:FFFF:FFFF:FFFF:FFFF'));
        self::assertFalse($range->contains('2001:db8:abcd:13::1'));
        self::assertFalse($range->contains('203.0.113.7'));
        self::assertTrue($range->isIpv6());
    }

    public function testASingleAddressMatchesOnlyItself(): void
    {
        $v4 = IpRange::parse('203.0.113.7');
        $v6 = IpRange::parse('2001:db8::1');
        self::assertNotNull($v4);
        self::assertNotNull($v6);

        self::assertTrue($v4->contains('203.0.113.7'));
        self::assertFalse($v4->contains('203.0.113.8'));
        self::assertTrue($v6->contains('2001:0db8:0:0:0:0:0:1'));
        self::assertFalse($v6->contains('2001:db8::2'));
    }

    public function testPackedAddresses(): void
    {
        self::assertSame("\xcb\x00\x71\x07", IpRange::packedAddress('203.0.113.7'));
        self::assertSame("\xcb\x00\x71\x07", IpRange::packedAddress('::ffff:203.0.113.7'));
        self::assertSame(16, strlen((string) IpRange::packedAddress('2001:db8::1')));
        self::assertNull(IpRange::packedAddress('203.0.113.0/24'));
        self::assertNull(IpRange::packedAddress(''));
    }
}
