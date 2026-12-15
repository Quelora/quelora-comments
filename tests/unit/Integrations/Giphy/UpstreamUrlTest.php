<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Giphy;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Giphy\UpstreamUrl;

/**
 * Query strings of Giphy URLs, set and stripped like `URL.searchParams`.
 */
final class UpstreamUrlTest extends TestCase
{
    public function testParametersAreSetOverTheEndpointsOwn(): void
    {
        $this->assertSame(
            'https://example.test/s?a=1&b=%2B&Q=x&q=caf%C3%A9+au+lait&api_key=k',
            UpstreamUrl::with('https://example.test/s?a=1&q=old&b=%2B&Q=x&q=older#frag', [
                'q' => 'café au lait',
                'api_key' => 'k',
            ]),
            'Every q goes, names are case-sensitive, the fragment is dropped.'
        );
        $this->assertSame('https://example.test/s?x=1', UpstreamUrl::with('https://example.test/s', ['x' => '1']));
        $this->assertSame('https://example.test/s?x=1', UpstreamUrl::with('https://example.test/s?', ['x' => '1']));
    }

    public function testAnEncodedNameIsTheSameParameter(): void
    {
        $this->assertSame(
            'https://example.test/s?api_key=new',
            UpstreamUrl::with('https://example.test/s?api%5Fkey=old', ['api_key' => 'new'])
        );
    }

    public function testTheKeyParameterIsStripped(): void
    {
        $this->assertSame(
            'https://media.example.test/1.gif?cid=c&ct=g',
            UpstreamUrl::without('https://media.example.test/1.gif?cid=c&api_key=secret&ct=g', 'api_key')
        );
        $this->assertSame(
            'https://media.example.test/1.gif',
            UpstreamUrl::without('https://media.example.test/1.gif?api_key=secret', 'api_key')
        );
        $this->assertSame(
            'https://media.example.test/1.gif?cid=c',
            UpstreamUrl::without('https://media.example.test/1.gif?cid=c', 'api_key'),
            'A URL without it is kept as written.'
        );
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function urls(): iterable
    {
        yield 'Giphy' => ['https://api.giphy.com/v1/gifs/search', true];
        yield 'capital scheme' => ['HTTPS://gifs.example.test/search', true];
        yield 'http' => ['http://gifs.example.test/search', false];
        yield 'no host' => ['https:///search', false];
        yield 'no scheme' => ['gifs.example.test/search', false];
        yield 'another scheme' => ['ftp://gifs.example.test/search', false];
        yield 'port' => ['https://gifs.example.test:8443/search', true];
        yield 'user info without a host' => ['https://user@/search', false];
        yield 'port without a host' => ['https://:443/search', false];
    }

    /**
     * @dataProvider urls
     */
    public function testOnlyHttpsUrlsWithAHostCarryTheKey(string $url, bool $https): void
    {
        $this->assertSame($https, UpstreamUrl::isHttps($url));
    }
}
