<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http\Access;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\Access\CorsPolicy;

/**
 * Covers which `Origin` values keep core's CORS headers on the plugin's namespace (decision D140): the site's own
 * origins over both schemes, those a filter adds, and no other.
 */
final class CorsPolicyTest extends TestCase
{
    public function testTheSitesOwnOriginsOverBothSchemes(): void
    {
        $policy = self::policy(['https://www.example.com/', 'https://www.example.com/wp']);

        self::assertSame(['https://www.example.com', 'http://www.example.com'], $policy->allowedOrigins());
        self::assertTrue($policy->allows('https://www.example.com'));
        self::assertTrue($policy->allows('HTTPS://WWW.EXAMPLE.COM'));
        self::assertTrue($policy->allows('https://www.example.com:443'));
        self::assertTrue($policy->allows('http://www.example.com'));
    }

    public function testAHomeAndASiteUrlOnDifferentHostsWithPorts(): void
    {
        $policy = self::policy(['http://localhost:8909', 'https://admin.example.org:8443/wordpress']);

        self::assertSame([
            'https://localhost:8909',
            'http://localhost:8909',
            'https://admin.example.org:8443',
            'http://admin.example.org:8443',
        ], $policy->allowedOrigins());
        self::assertTrue($policy->allows('http://localhost:8909'));
        self::assertFalse($policy->allows('http://localhost'), 'Another port is another origin.');
        self::assertFalse($policy->allows('http://localhost:8889'));
    }

    public function testForeignOriginsAreNotAllowed(): void
    {
        $policy = self::policy(['https://www.example.com']);

        $foreign = [
            'https://evil.example',
            'https://www.example.com.evil.example',
            'https://example.com',
            'https://sub.www.example.com',
            'null',
            'file://',
            'chrome-extension://abc',
            'https://user@www.example.com',
            '',
        ];
        foreach ($foreign as $origin) {
            self::assertFalse($policy->allows($origin), $origin);
        }
    }

    public function testTheFilterAddsOrReplacesOrigins(): void
    {
        $seen = null;
        $policy = new CorsPolicy(
            static fn (): array => ['https://www.example.com'],
            static function (array $origins) use (&$seen): array {
                $seen = $origins;

                return [...$origins, 'https://App.Example.net/', 'not an origin', 42];
            }
        );

        self::assertTrue($policy->allows('https://app.example.net'));
        self::assertTrue($policy->allows('https://www.example.com'));
        self::assertFalse($policy->allows('http://app.example.net'), 'Only the scheme the filter names.');
        self::assertSame(['https://www.example.com', 'http://www.example.com'], $seen);

        $replaced = new CorsPolicy(
            static fn (): array => ['https://www.example.com'],
            static fn (array $origins): array => ['https://only.example.org']
        );
        self::assertFalse($replaced->allows('https://www.example.com'), 'A filter may also remove the defaults.');
        self::assertTrue($replaced->allows('https://only.example.org'));

        $broken = new CorsPolicy(
            static fn (): array => ['https://www.example.com'],
            static fn (array $origins): string => 'x'
        );
        self::assertTrue($broken->allows('https://www.example.com'), 'A filter that returns no list is ignored.');
    }

    public function testNormalisation(): void
    {
        self::assertSame('https://example.com', CorsPolicy::normalize('https://Example.COM:443/path?x#y'));
        self::assertSame('http://example.com:8080', CorsPolicy::normalize('http://example.com:8080'));
        self::assertSame('http://[::1]:8080', CorsPolicy::normalize('http://[::1]:8080'));
        self::assertNull(CorsPolicy::normalize('ftp://example.com'));
        self::assertNull(CorsPolicy::normalize('https://example.com:99999'));
        self::assertNull(CorsPolicy::normalize('//example.com'));
    }

    public function testTheNamespace(): void
    {
        self::assertTrue(CorsPolicy::covers('/quelora/v1'));
        self::assertTrue(CorsPolicy::covers('/quelora/v1/posts/abc/thread'));
        self::assertTrue(CorsPolicy::covers('/quelora/v1/admin/settings/access'));
        // WordPress serves the namespace whatever the case of its letters (S-23).
        self::assertTrue(CorsPolicy::covers('/QUELORA/v1/posts/abc/thread'));
        self::assertTrue(CorsPolicy::covers('/Quelora/V1'));
        self::assertFalse(CorsPolicy::covers('/quelora/v10/x'));
        self::assertFalse(CorsPolicy::covers('/wp/v2/posts'));
        self::assertFalse(CorsPolicy::covers('/'));
    }

    /**
     * @param list<string> $urls
     */
    private static function policy(array $urls): CorsPolicy
    {
        return new CorsPolicy(static fn (): array => $urls, static fn (array $origins): array => $origins);
    }
}
