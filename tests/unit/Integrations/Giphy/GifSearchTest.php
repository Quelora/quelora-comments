<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Giphy;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Crypto\EncryptionKey;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Settings\Site\GiphySettings;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Integrations\Giphy\GifSearch;
use Quelora\Comments\Integrations\Giphy\GiphyFailure;
use Quelora\Comments\Integrations\Giphy\GiphyUnavailable;
use Quelora\Comments\Tests\Unit\Doubles\FixedKeySource;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\InMemoryTransients;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * GIF search and trending through the site's key (specs/services.md §13) on recorded Giphy answers
 * (tests/fixtures/giphy/): the request, the mapping of the answer, the cache, and the failures, which are never
 * cached and never log the key.
 */
final class GifSearchTest extends TestCase
{
    private const KEY = 'synthetic-giphy-key-0001';

    private InMemoryTransients $cache;

    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->cache = new InMemoryTransients();
        $this->log = [];
    }

    public function testASearchAsksGiphyWithTheOriginalParameters(): void
    {
        $http = RecordedRemoteHttp::giphy('search-full.json');

        $this->search($http)->search('happy cat', 40);

        $this->assertCount(1, $http->requests);
        $request = $http->requests[0];
        $this->assertSame(
            'https://api.giphy.com/v1/gifs/search?api_key=' . self::KEY
                . '&q=happy+cat&limit=40&offset=40&rating=g&lang=en',
            $request['url']
        );
        $this->assertSame(['Accept' => 'application/json'], $request['headers']);
        $this->assertSame(5.0, $request['timeout']);
    }

    public function testTrendingSendsNeitherAQueryNorALanguage(): void
    {
        $http = RecordedRemoteHttp::giphy('trending-full.json');

        $this->search($http)->trending(0);

        $this->assertSame(
            'https://api.giphy.com/v1/gifs/trending?api_key=' . self::KEY . '&limit=40&offset=0&rating=g',
            $http->requests[0]['url']
        );
    }

    public function testAFullPageHasMoreUntilTheLastPage(): void
    {
        $first = $this->search(RecordedRemoteHttp::giphy('search-full.json'))->search('cat', 0);
        $this->assertCount(40, $first->gifs);
        $this->assertTrue($first->hasMore);
        $this->assertSame(
            [
                'id' => 'SyntheticGif0001',
                'url' => 'https://media2.giphy.com/media/v1.Y2lkPXN5bnRoZXRpYw/SyntheticGif0001/100.gif'
                    . '?cid=synthetic0cid&ep=v1_gifs_search&rid=100.gif&ct=g',
                'title' => 'Synthetic GIF 1',
            ],
            $first->gifs[0]
        );
        $this->assertTrue($this->search(RecordedRemoteHttp::giphy('search-full.json'))->search('cat', 40)->hasMore);
        $this->assertFalse(
            $this->search(RecordedRemoteHttp::giphy('search-full.json'))->search('cat', 80)->hasMore,
            'The third page is the last.'
        );
        $trending = $this->search(RecordedRemoteHttp::giphy('trending-full.json'))->trending(0);
        $this->assertCount(40, $trending->gifs);
        $this->assertTrue($trending->hasMore);
    }

    public function testItemsAreMappedAndInvalidOnesDropped(): void
    {
        $page = $this->search(RecordedRemoteHttp::giphy('search-mixed.json'))->search('cat', 0);

        $this->assertSame(
            [
                ['SyntheticGif0001', '/SyntheticGif0001/100.gif', 'Synthetic GIF 1'],
                ['SyntheticGif0002', '/SyntheticGif0002/200.gif', 'Synthetic GIF 2'],
                ['SyntheticGif0003', '/SyntheticGif0003/giphy.gif', 'Synthetic GIF 3'],
                ['SyntheticGif0008', '/SyntheticGif0008/100.gif', ''],
                ['SyntheticGif0009', '/SyntheticGif0009/100.gif', 'Synthetic GIF 9'],
                ['SyntheticGif0012', '/SyntheticGif0012/100.gif', ''],
            ],
            array_map(
                static fn (array $gif): array => [
                    $gif['id'],
                    (string) preg_replace('#^https://media\d\.giphy\.com/media(/v1\.[^/]+)?|\?.*$#', '', $gif['url']),
                    $gif['title'],
                ],
                $page->gifs
            )
        );
        $this->assertFalse($page->hasMore, 'Fewer than 40.');
    }

    public function testTheKeyNeverReachesThePage(): void
    {
        $page = $this->search(RecordedRemoteHttp::giphy('search-mixed.json'))->search('cat', 0);

        $encoded = (string) json_encode($page->toArray());
        $this->assertStringNotContainsString(self::KEY, $encoded);
        $this->assertStringNotContainsString('api_key', $encoded);
        $this->assertStringNotContainsString('pagination', $encoded);
        $this->assertSame(
            'https://media1.giphy.com/media/SyntheticGif0009/100.gif?cid=synthetic0cid',
            $page->gifs[4]['url'],
            'Only the api_key parameter goes.'
        );
        $this->assertSame(['gifs', 'hasMore'], array_keys($page->toArray()));
    }

    public function testAnEmptyAnswerIsAnEmptyPage(): void
    {
        foreach (['empty.json', 'no-data.json'] as $fixture) {
            $page = $this->search(RecordedRemoteHttp::giphy($fixture))->search('nothing', 0);

            $this->assertSame(['gifs' => [], 'hasMore' => false], $page->toArray(), $fixture);
        }
    }

    public function testAPageIsCachedWithTheOriginalTtl(): void
    {
        $http = RecordedRemoteHttp::giphy('search-full.json');
        $search = $this->search($http);

        $first = $search->search('cat', 0);
        $second = $search->search('cat', 0);

        $this->assertCount(1, $http->requests, 'The second call is served from the cache.');
        $this->assertEquals($first, $second);
        $name = 'quelora_giphy:search:' . md5('cat') . ':offset:0';
        $this->assertSame([$name], array_keys($this->cache->entries));
        $this->assertSame(3600, $this->cache->entries[$name]['ttl']);
        $this->assertSame($first->toArray(), $this->cache->entries[$name]['value']);

        $search->search('cat', 40);
        $search->search('dog', 0);
        $this->assertCount(3, $http->requests, 'Another offset or text is another page.');
    }

    public function testSearchPagesAreNotCachedWhenOnlyTrendingIsCached(): void
    {
        $http = RecordedRemoteHttp::giphy('search-full.json');
        $search = $this->searchWith($this->giphy([]), $http, 5.0, false);

        $search->search('cat', 0);
        $search->search('cat', 0);
        $search->trending(0);
        $search->trending(0);

        $this->assertCount(3, $http->requests, 'Each search asks Giphy; trending is asked once.');
        $this->assertSame(['quelora_giphy:trending:offset:0'], array_keys($this->cache->entries));
    }

    public function testTrendingIsCachedFor15Minutes(): void
    {
        $http = RecordedRemoteHttp::giphy('trending-full.json');
        $search = $this->search($http);

        $search->trending(0);
        $search->trending(0);

        $this->assertCount(1, $http->requests);
        $this->assertSame(900, $this->cache->entries['quelora_giphy:trending:offset:0']['ttl']);
    }

    public function testEveryCacheNameFitsATransient(): void
    {
        $url = 'https://example.test/' . str_repeat('x', 480);
        $name = GifSearch::cacheName('search', $url, str_repeat('é', 100), 80);

        $this->assertLessThanOrEqual(172, strlen($name));
        $this->assertMatchesRegularExpression('/^quelora_giphy:search:[0-9a-f]{8}:[0-9a-f]{32}:offset:80$/', $name);
    }

    public function testAForeignCachedValueIsIgnored(): void
    {
        $this->cache->set('quelora_giphy:trending:offset:0', ['gifs' => 'nope'], 900);
        $http = RecordedRemoteHttp::giphy('trending-full.json');

        $this->assertCount(40, $this->search($http)->trending(0)->gifs);
        $this->assertCount(1, $http->requests);
    }

    public function testACustomEndpointKeepsItsParametersAndHasItsOwnCache(): void
    {
        $http = RecordedRemoteHttp::giphy('search-full.json');
        $url = 'https://gifs.example.test/v1/search?tenant=blue&limit=5&api_key=stale#top';

        $this->search($http, ['searchUrl' => $url])->search('cat', 0);

        $this->assertSame(
            'https://gifs.example.test/v1/search?tenant=blue&api_key=' . self::KEY
                . '&q=cat&limit=40&offset=0&rating=g&lang=en',
            $http->requests[0]['url']
        );
        $this->assertSame(
            ['quelora_giphy:search:' . substr(hash('sha256', $url), 0, 8) . ':' . md5('cat') . ':offset:0'],
            array_keys($this->cache->entries)
        );
    }

    public function testACustomEndpointThatIsNotHttpsIsNotAsked(): void
    {
        $http = RecordedRemoteHttp::giphy('trending-full.json');

        try {
            $this->search($http, ['trendingUrl' => 'http://gifs.example.test/trending'])->trending(0);
            $this->fail('An http endpoint would receive the key in clear text.');
        } catch (GiphyFailure) {
        }

        $this->assertSame([], $http->requests);
        $this->assertSame(
            ['Quelora Comments: GIF trending failed. Giphy: the custom trending URL is not an https URL.'],
            $this->log
        );
        $this->assertSame([], $this->cache->entries);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'invalid key' => [RecordedRemoteHttp::giphy('error-401.json', 401), 'Giphy: HTTP 401.'];
        yield 'rate limited' => [RecordedRemoteHttp::giphy('error-429.json', 429), 'Giphy: HTTP 429.'];
        yield 'proxy page' => [RecordedRemoteHttp::giphy('proxy-error.html', 502), 'Giphy: HTTP 502.'];
        yield 'not JSON' => [RecordedRemoteHttp::giphy('proxy-error.html'), 'Giphy: the answer is not JSON.'];
        yield 'JSON null' => [RecordedRemoteHttp::body('null'), 'Giphy: the answer is not JSON.'];
        yield 'data is no list' => [
            RecordedRemoteHttp::giphy('data-object.json'),
            'Giphy: the answer has no data list.',
        ];
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 5001 ms'),
            'Giphy: http_request_failed: cURL error 28: Operation timed out after 5001 ms',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testAFailureIsLoggedWithoutTheKeyAndNotCached(RecordedRemoteHttp $http, string $reason): void
    {
        $search = $this->search($http);

        foreach ([1, 2] as $attempt) {
            try {
                $search->search('cat', 0);
                $this->fail('Giphy gave no usable answer.');
            } catch (GiphyFailure) {
            }
        }

        $this->assertCount(2, $http->requests, 'Failures are not cached.');
        $this->assertSame([], $this->cache->entries);
        $this->assertSame(array_fill(0, 2, 'Quelora Comments: GIF search failed. ' . $reason), $this->log);
    }

    public function testATransportMessageNamingTheKeyIsMasked(): void
    {
        $http = RecordedRemoteHttp::failing('http_request_failed: no route to ?api_key=' . self::KEY);

        try {
            $this->search($http)->trending(0);
        } catch (GiphyFailure) {
        }

        $this->assertSame(
            ['Quelora Comments: GIF trending failed. Giphy: http_request_failed: no route to ?api_key=***'],
            $this->log
        );
    }

    public function testWithoutAKeyGiphyIsNotAsked(): void
    {
        $http = RecordedRemoteHttp::giphy('search-full.json');

        try {
            $this->search($http, ['apiKey' => ''])->search('cat', 0);
            $this->fail('No key, no search.');
        } catch (GiphyUnavailable) {
        }

        $this->assertSame([], $http->requests);
        $this->assertSame(['Quelora Comments: GIF search failed. no Giphy key is set.'], $this->log);
    }

    public function testAKeyThatCannotBeDecryptedIsNoKey(): void
    {
        $options = new InMemoryOptionStore();
        (new SiteSettingsStore($options, new SecretCipher(FixedKeySource::vectorKey())))
            ->save(['giphy' => ['apiKey' => self::KEY]]);
        $otherSite = new SecretCipher(new FixedKeySource(EncryptionKey::fromHex(str_repeat('ab', 32))));
        $giphy = (new SiteSettingsStore($options, $otherSite))->load()->giphy();
        $http = RecordedRemoteHttp::giphy('search-full.json');

        try {
            $this->searchWith($giphy, $http)->trending(0);
            $this->fail('An undecryptable key is no key.');
        } catch (GiphyUnavailable) {
        }

        $this->assertSame([], $http->requests);
        $this->assertSame(
            [
                'Quelora Comments: GIF trending failed. the stored Giphy key cannot be decrypted; enter it again in '
                    . 'the settings.',
            ],
            $this->log
        );
    }

    /**
     * @return iterable<string, array{mixed, float}>
     */
    public static function timeouts(): iterable
    {
        yield 'a number' => [2.5, 2.5];
        yield 'a numeric string' => ['3', 3.0];
        yield 'too short' => [0, 1.0];
        yield 'too long' => [60, 10.0];
        yield 'not a number' => ['soon', 5.0];
    }

    /**
     * @dataProvider timeouts
     */
    public function testTheTimeoutIsKeptWithinItsBounds(mixed $filtered, float $seconds): void
    {
        $http = RecordedRemoteHttp::giphy('empty.json');

        $this->searchWith($this->giphy([]), $http, $filtered)->trending(0);

        $this->assertSame($seconds, $http->requests[0]['timeout']);
    }

    /**
     * The search on a site whose `giphy` module holds the test key and these values.
     *
     * @param array<string, string> $giphy
     */
    private function search(RecordedRemoteHttp $http, array $giphy = []): GifSearch
    {
        return $this->searchWith($this->giphy($giphy), $http);
    }

    private function searchWith(
        GiphySettings $giphy,
        RecordedRemoteHttp $http,
        mixed $timeout = 5.0,
        bool $cacheSearches = true
    ): GifSearch {
        return new GifSearch(
            static fn (): GiphySettings => $giphy,
            $http,
            $timeout,
            $this->cache,
            function (string $line): void {
                $this->log[] = $line;
            },
            $cacheSearches
        );
    }

    /**
     * @param array<string, string> $giphy
     */
    private function giphy(array $giphy): GiphySettings
    {
        $store = new SiteSettingsStore(new InMemoryOptionStore(), new SecretCipher(FixedKeySource::vectorKey()));
        $store->save(['giphy' => $giphy + ['apiKey' => self::KEY]]);

        return $store->load()->giphy();
    }
}
