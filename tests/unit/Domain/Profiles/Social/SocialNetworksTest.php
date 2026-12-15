<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles\Social;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;

/**
 * Covers the handles of members' social accounts and the links built from them (decision D145, plan
 * specs/social-accounts.md §2).
 */
final class SocialNetworksTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function normalized(): iterable
    {
        yield 'a leading @ goes' => ['instagram', '  @ana.lopez ', 'ana.lopez'];
        yield 'only one @ goes' => ['x', '@@ana', '@ana'];
        yield 'the case stays' => ['x', 'AnaLopez', 'AnaLopez'];
        yield 'a number loses spaces, dashes, dots and brackets' => ['whatsapp', '+54 (11) 5555-12.34', '541155551234'];
        yield 'the website is only trimmed' => ['website', ' https://ana.example/ ', 'https://ana.example/'];
    }

    /**
     * @dataProvider normalized
     */
    public function testNormalizesWhatAMemberTypes(string $network, string $raw, string $expected): void
    {
        self::assertSame($expected, SocialNetworks::normalize($network, $raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function accepted(): iterable
    {
        yield 'instagram' => ['instagram', 'ana.lopez_01'];
        yield 'x' => ['x', 'Ana_Lopez'];
        yield 'tiktok' => ['tiktok', 'ana.lopez'];
        yield 'youtube' => ['youtube', 'Ana-Lopez.tv'];
        yield 'linkedin' => ['linkedin', 'ana-lopez-1a2b3c'];
        yield 'whatsapp' => ['whatsapp', '541155551234'];
        yield 'an empty value removes the account' => ['instagram', ''];
        yield 'the longest x handle' => ['x', str_repeat('a', 15)];
    }

    /**
     * @dataProvider accepted
     */
    public function testAcceptsHandles(string $network, string $value): void
    {
        self::assertNull(SocialNetworks::handleRefusal($network, $value));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function refused(): iterable
    {
        yield 'a URL' => ['instagram', 'https://instagram.com/ana', SocialNetworks::INVALID];
        yield 'a long URL is invalid, not too long' => ['x', 'https://evil.example/' . str_repeat('a', 40), 'invalid'];
        yield 'a protocol-relative link' => ['tiktok', '//evil.example', SocialNetworks::INVALID];
        yield 'a script' => ['youtube', '<script>alert(1)</script>', SocialNetworks::INVALID];
        yield 'a javascript: link' => ['linkedin', 'javascript:alert(1)', SocialNetworks::INVALID];
        yield 'a quote' => ['instagram', 'ana"onmouseover', SocialNetworks::INVALID];
        yield 'a space' => ['x', 'ana lopez', SocialNetworks::INVALID];
        yield 'a Cyrillic lookalike' => ['instagram', "an\u{0430}", SocialNetworks::INVALID];
        yield 'a fullwidth letter' => ['x', "\u{FF41}na", SocialNetworks::INVALID];
        yield 'a path' => ['linkedin', 'ana/../admin', SocialNetworks::INVALID];
        yield 'a query' => ['youtube', 'ana?x=1', SocialNetworks::INVALID];
        yield 'a dot in an x handle' => ['x', 'ana.lopez', SocialNetworks::INVALID];
        yield 'too long for x' => ['x', str_repeat('a', 16), SocialNetworks::TOO_LONG];
        yield 'too long for instagram' => ['instagram', str_repeat('a', 31), SocialNetworks::TOO_LONG];
        yield 'too short for youtube' => ['youtube', 'ab', SocialNetworks::INVALID];
        yield 'a leading dot on instagram' => ['instagram', '.ana', SocialNetworks::INVALID];
        yield 'two dots on instagram' => ['instagram', 'ana..lopez', SocialNetworks::INVALID];
        yield 'a trailing dot on tiktok' => ['tiktok', 'ana.', SocialNetworks::INVALID];
        yield 'a handle like an address' => ['instagram', 'evil.com', SocialNetworks::INVALID];
        yield 'a handle like an address in capitals' => ['tiktok', 'EVIL.IO', SocialNetworks::INVALID];
        yield 'a handle like an address on youtube' => ['youtube', 'free-prizes.xyz', SocialNetworks::INVALID];
        yield 'a number with a letter' => ['whatsapp', '5411555a1234', SocialNetworks::INVALID];
        yield 'a number too short' => ['whatsapp', '1234567', SocialNetworks::INVALID];
        yield 'a number starting with 0' => ['whatsapp', '01155551234', SocialNetworks::INVALID];
        yield 'a number too long' => ['whatsapp', '1234567890123456', SocialNetworks::TOO_LONG];
        yield 'an unknown network' => ['facebook', 'ana', SocialNetworks::INVALID];
    }

    /**
     * @dataProvider refused
     */
    public function testRefusesAnythingButAHandle(string $network, string $value, string $code): void
    {
        self::assertSame($code, SocialNetworks::handleRefusal($network, $value));
    }

    public function testBuildsEachLinkFromTheNetworksPattern(): void
    {
        self::assertSame('https://instagram.com/ana.lopez', SocialNetworks::url('instagram', 'ana.lopez'));
        self::assertSame('https://x.com/ana', SocialNetworks::url('x', 'ana'));
        self::assertSame('https://www.tiktok.com/@ana', SocialNetworks::url('tiktok', 'ana'));
        self::assertSame('https://www.youtube.com/@ana-tv', SocialNetworks::url('youtube', 'ana-tv'));
        self::assertSame('https://www.linkedin.com/in/ana-lopez', SocialNetworks::url('linkedin', 'ana-lopez'));
        self::assertSame('https://wa.me/541155551234', SocialNetworks::url('whatsapp', '541155551234'));
        self::assertSame('https://ana.example/', SocialNetworks::url('website', 'https://ana.example/'));
    }

    public function testShowsTheValueNextToTheNetwork(): void
    {
        self::assertSame('+541155551234', SocialNetworks::display('whatsapp', '541155551234'));
        self::assertSame('ana.example/blog', SocialNetworks::display('website', 'https://ana.example/blog/'));
        self::assertSame('ana', SocialNetworks::display('x', 'ana'));
    }

    public function testKnowsItsNetworks(): void
    {
        self::assertTrue(SocialNetworks::isNetwork('whatsapp'));
        self::assertFalse(SocialNetworks::isNetwork('facebook'));
        self::assertFalse(SocialNetworks::isNetwork(1));
    }
}
