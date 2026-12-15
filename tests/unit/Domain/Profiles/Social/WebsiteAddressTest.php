<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles\Social;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\Social\SocialNetworks;
use Quelora\Comments\Domain\Profiles\Social\WebsiteAddress;

/**
 * Covers the website of members' social accounts (decision D145, plan specs/social-accounts.md §2.3).
 */
final class WebsiteAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        yield 'a domain' => ['https://ana.example'];
        yield 'a path' => ['https://www.ana-lopez.example/blog/post-1?ref=a#top'];
        yield 'the default port' => ['https://ana.example:443/'];
        yield 'a capital scheme' => ['HTTPS://ana.example'];
    }

    /**
     * @dataProvider accepted
     */
    public function testAcceptsAnHttpsAddress(string $value): void
    {
        self::assertNull(WebsiteAddress::refusal($value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'http' => ['http://ana.example'];
        yield 'no scheme' => ['ana.example'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'a protocol-relative address' => ['//ana.example'];
        yield 'a user name' => ['https://admin@ana.example'];
        yield 'a password' => ['https://a:b@ana.example'];
        yield 'another port' => ['https://ana.example:8443'];
        yield 'an IPv4 address' => ['https://192.168.1.10/'];
        yield 'an IPv6 address' => ['https://[::1]/'];
        yield 'a host without a dot' => ['https://localhost/'];
        yield 'a numeric top-level domain' => ['https://ana.123'];
        yield 'punycode' => ['https://xn--nstagram-y1a.com'];
        yield 'a non-ASCII host' => ["https://\u{0430}na.example"];
        yield 'a space' => ['https://ana.example/a b'];
        yield 'a quote' => ['https://ana.example/"onmouseover="x'];
        yield 'an angle bracket' => ['https://ana.example/<script>'];
        yield 'a network host' => ['https://instagram.com/ana'];
        yield 'a network subdomain' => ['https://www.youtube.com/@ana'];
        yield 'a shortener' => ['https://bit.ly/abc'];
        yield 'a lookalike with rn' => ['https://www.instagrarn.example'];
        yield 'a lookalike with digits' => ['https://y0utube-login.example'];
        yield 'a lookalike with l for i' => ['https://linkedln.example'];
        yield 'a brand inside a host' => ['https://free-tiktok-coins.example'];
    }

    /**
     * @dataProvider refused
     */
    public function testRefusesAnythingElse(string $value): void
    {
        self::assertSame(SocialNetworks::INVALID, WebsiteAddress::refusal($value));
    }

    public function testRefusesALongAddress(): void
    {
        $value = 'https://ana.example/' . str_repeat('a', 181);

        self::assertSame(SocialNetworks::TOO_LONG, WebsiteAddress::refusal($value));
        self::assertNull(WebsiteAddress::refusal(substr($value, 0, 200)));
    }

    public function testAsksWordPressLastAndOnlyWhenGiven(): void
    {
        $asked = [];
        $remote = static function (string $url) use (&$asked): bool {
            $asked[] = $url;

            return false;
        };

        self::assertSame(SocialNetworks::INVALID, WebsiteAddress::refusal('https://ana.example', $remote));
        self::assertSame(SocialNetworks::INVALID, WebsiteAddress::refusal('http://ana.example', $remote));
        self::assertSame(['https://ana.example'], $asked);
        self::assertNull(WebsiteAddress::refusal('https://ana.example', static fn (): bool => true));
    }

    public function testReducesAHostToItsLook(): void
    {
        self::assertSame('instagram', WebsiteAddress::skeleton('INSTAGRArn'));
        self::assertSame('youtube', WebsiteAddress::skeleton('y0utube'));
        self::assertSame('iinkedin', WebsiteAddress::skeleton('l1nkedin'));
    }
}
