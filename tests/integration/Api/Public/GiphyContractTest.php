<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\Giphy\GifSearch;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\RestDispatcher;
use WP_Error;

/**
 * `GET /giphy/search` and `GET /giphy/trending` (specs/public-api.md §7, specs/services.md §13, decision D35) through
 * the plugin's routes, against the golden fixtures and with Giphy's recorded answers (tests/fixtures/giphy/) served
 * by `pre_http_request`: nothing reaches the network.
 *
 * The recordings hold the original's validation answers and its 503 without a key; its success answers depend on
 * Giphy and were not recorded, so the success shape is checked against the spec. The administrator's GIF switch is
 * the plugin's own check (403), which comes after validation; the 503 cases turn it on, as the original had none.
 */
final class GiphyContractTest extends PublicRoutesTestCase
{
    private const KEY = 'synthetic-giphy-key-0001';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error The answer every Giphy request gets. */
    private array|WP_Error $answer = [];

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerGiphy'], 10, 3);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-giphy-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->answerWith('search-full.json');
    }

    public function tear_down(): void
    {
        ini_set('error_log', $this->previousLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
        parent::tear_down();
    }

    /**
     * The `pre_http_request` filter: records the request and answers the prepared response.
     *
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return array<string, mixed>|WP_Error
     */
    public function answerGiphy(mixed $preempt, array $args, string $url): array|WP_Error
    {
        $this->requests[] = ['url' => $url, 'args' => $args];

        return $this->answer;
    }

    public function test_invalid_queries_answer_as_recorded(): void
    {
        $this->saveKey();
        foreach (['search-missing-q', 'search-invalid-offset', 'trending-invalid-offset'] as $case) {
            $fixture = $this->fixture('giphy/' . $case);

            ContractAssert::matches(
                $fixture,
                (new RestDispatcher())->dispatch($fixture, [], ['X-Client-Id' => self::CLIENT_ID])
            );
        }
        $this->assertSame([], $this->requests);
    }

    public function test_without_a_key_the_routes_answer_as_recorded(): void
    {
        $this->switchGifs(true);
        foreach (['search', 'trending'] as $case) {
            $fixture = $this->fixture('giphy/' . $case);

            ContractAssert::matches(
                $fixture,
                (new RestDispatcher())->dispatch($fixture, [], ['X-Client-Id' => self::CLIENT_ID])
            );
        }
        $this->assertSame([], $this->requests);
        $this->assertStringContainsString(
            'Quelora Comments: GIF search failed. no Giphy key is set.',
            (string) file_get_contents($this->log)
        );
    }

    public function test_with_the_switch_off_giphy_is_not_asked(): void
    {
        $this->saveKey();
        $this->switchGifs(false);

        foreach (['/giphy/search?q=cat', '/giphy/trending'] as $path) {
            $response = $this->dispatch('GET', $path);

            $this->assertSame(403, $response->get_status(), $path);
            $this->assertSame(['error' => 'GIF service disabled'], $this->body($response));
        }
        $this->assertSame([], $this->requests);
    }

    public function test_a_search_answers_the_shape_the_widget_reads(): void
    {
        $this->enable();

        $response = $this->dispatch('GET', '/giphy/search?q=%20Happy%20CAT%20&offset=40');

        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);
        $this->assertSame(['gifs', 'hasMore'], array_keys($body));
        $this->assertTrue($body['hasMore']);
        $this->assertCount(40, $body['gifs']);
        foreach ($body['gifs'] as $gif) {
            $this->assertSame(['id', 'url', 'title'], array_keys($gif));
            $this->assertMatchesRegularExpression('/^SyntheticGif\d{4}$/', $gif['id']);
            $this->assertStringStartsWith('https://media', $gif['url']);
        }
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame(
            'https://api.giphy.com/v1/gifs/search?api_key=' . self::KEY
                . '&q=happy+cat&limit=40&offset=40&rating=g&lang=en',
            $request['url']
        );
        $this->assertSame('GET', $request['args']['method']);
        $this->assertEquals(GifSearch::DEFAULT_TIMEOUT, $request['args']['timeout']);
        $this->assertTrue($request['args']['reject_unsafe_urls'], 'Private hosts are refused.');
        $this->assertSame(0, $request['args']['redirection'], 'The key never follows a redirect.');
        $this->assertSame('', (string) file_get_contents($this->log));
    }

    public function test_trending_answers_the_same_shape(): void
    {
        $this->enable();
        $this->answerWith('trending-full.json');

        $response = $this->dispatch('GET', '/giphy/trending?offset=80');

        $this->assertSame(200, $response->get_status());
        $body = $this->body($response);
        $this->assertCount(40, $body['gifs']);
        $this->assertFalse($body['hasMore'], 'The third page is the last.');
        $this->assertSame(
            'https://api.giphy.com/v1/gifs/trending?api_key=' . self::KEY . '&limit=40&offset=80&rating=g',
            $this->requests[0]['url']
        );
    }

    public function test_the_key_never_reaches_the_browser(): void
    {
        $this->enable();
        $this->answerWith('search-mixed.json');

        $sent = $this->serve('GET', '/giphy/search?q=cat');

        $this->assertSame(200, $sent['status']);
        $this->assertStringNotContainsString(self::KEY, $sent['body']);
        $this->assertStringNotContainsString('api_key', $sent['body']);
        $this->assertCount(6, json_decode($sent['body'], true)['gifs']);
    }

    public function test_a_page_is_served_from_the_cache_for_the_original_ttl(): void
    {
        $this->useDropInCache();
        $this->enable();

        $first = $this->body($this->dispatch('GET', '/giphy/search?q=cat'));
        $this->newRequest();
        $second = $this->body($this->dispatch('GET', '/giphy/search?q=CAT '));

        $this->assertSame($first, $second);
        $this->assertCount(1, $this->requests, 'The same text and offset are not asked again.');

        $this->dispatch('GET', '/giphy/search?q=cat&offset=40');
        $this->assertCount(2, $this->requests, 'Another page is another request.');
    }

    public function test_without_a_persistent_cache_only_trending_pages_are_cached(): void
    {
        $this->assertNoPersistentCache();
        $this->enable();

        $this->dispatch('GET', '/giphy/search?q=cat');
        $this->newRequest();
        $this->dispatch('GET', '/giphy/search?q=cat');

        // A transient is an options row here: one per search text would let visitors fill the table.
        $this->assertCount(2, $this->requests, 'Search pages are not cached.');
        $this->assertFalse(get_option('_transient_' . GifSearch::cacheName('search', null, 'cat', 0)));

        $this->answerWith('trending-full.json');
        $this->dispatch('GET', '/giphy/trending');
        $this->dispatch('GET', '/giphy/trending?offset=0');
        $this->assertCount(3, $this->requests);
        $this->assertTtl(GifSearch::cacheName('trending', null, null, 0), 900);
    }

    public function test_failures_answer_502_and_are_not_cached(): void
    {
        $this->enable();
        $this->answerWith('error-429.json', 429);

        foreach ([1, 2] as $attempt) {
            $search = $this->dispatch('GET', '/giphy/search?q=zebracorn');
            $this->assertSame(502, $search->get_status());
            $this->assertSame(['error' => 'Failed to fetch GIFs'], $this->body($search));
        }
        $this->assertCount(2, $this->requests, 'An error is not cached.');

        $this->answer = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 ms');
        $trending = $this->dispatch('GET', '/giphy/trending');
        $this->assertSame(502, $trending->get_status());
        $this->assertSame(['error' => 'Failed to fetch trending GIFs'], $this->body($trending));

        $this->answerWith('proxy-error.html');
        $this->assertSame(502, $this->dispatch('GET', '/giphy/trending?offset=40')->get_status());

        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('Quelora Comments: GIF search failed. Giphy: HTTP 429.', $log);
        $this->assertStringContainsString(
            'Quelora Comments: GIF trending failed. Giphy: http_request_failed: cURL error 28',
            $log
        );
        $this->assertStringContainsString(
            'Quelora Comments: GIF trending failed. Giphy: the answer is not JSON.',
            $log
        );
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('zebracorn', $log, 'No search text either.');
    }

    public function test_a_custom_endpoint_must_be_https(): void
    {
        $this->enable(['searchUrl' => 'https://gifs.example.test/search?tenant=blue']);

        $this->assertSame(200, $this->dispatch('GET', '/giphy/search?q=cat')->get_status());
        $this->assertStringStartsWith(
            'https://gifs.example.test/search?tenant=blue&api_key=' . self::KEY . '&q=cat&',
            $this->requests[0]['url']
        );

        $this->enable(['trendingUrl' => 'http://gifs.example.test/trending']);
        $response = $this->dispatch('GET', '/giphy/trending');

        $this->assertSame(502, $response->get_status());
        $this->assertSame(['error' => 'Failed to fetch trending GIFs'], $this->body($response));
        $this->assertCount(1, $this->requests, 'The key is never sent in clear text.');
        $this->assertStringContainsString(
            'Giphy: the custom trending URL is not an https URL.',
            (string) file_get_contents($this->log)
        );
    }

    public function test_the_routes_have_the_original_rate_limits(): void
    {
        $this->usePersistentCache();
        $this->enable();

        $statuses = [];
        for ($i = 0; $i < 11; ++$i) {
            $statuses[] = $this->dispatch('GET', '/giphy/trending?offset=x')->get_status();
        }

        $this->assertSame(array_merge(array_fill(0, 10, 400), [429]), $statuses, 'The strict limiter: 10 per 2 s.');
    }

    public function test_without_a_persistent_cache_an_anonymous_search_loop_is_refused_at_the_strict_limit(): void
    {
        // Decision D88: anonymous searches create no row, so they are counted per address in the rate events table.
        $this->assertNoPersistentCache();
        $this->enable();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/giphy/search?q=cat' . $i)->get_status(), 'Search ' . $i);
        }

        $served = $this->serve('GET', '/giphy/search?q=dog');

        $this->assertSame(429, $served['status']);
        $this->assertSame('Too many requests. Please slow down. [Strict]', $served['body']);
        $this->assertSame('text/plain; charset=utf-8', $served['headers']['Content-Type']);
        $this->assertCount(10, $this->requests, 'The refused search never reached Giphy.');
        $this->assertSame(429, $this->dispatch('GET', '/giphy/trending')->get_status(), 'Trending counts too.');
        $this->assertSame(2, $this->rateEventRows(), 'One row per limiter and window, for the address.');
        $this->clock->advance(2000);
        $this->assertSame(200, $this->dispatch('GET', '/giphy/search?q=dog')->get_status());
    }

    public function test_with_a_persistent_cache_searches_are_counted_in_the_object_cache_only(): void
    {
        $this->usePersistentCache();
        $this->enable();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $this->dispatch('GET', '/giphy/search?q=cat' . $i)->get_status(), 'Search ' . $i);
        }

        $this->assertSame(429, $this->dispatch('GET', '/giphy/search?q=dog')->get_status());
        $this->assertSame(0, $this->rateEventRows());
    }

    /**
     * Turns GIFs on with the test key.
     *
     * @param array<string, string> $giphy Other values of the `giphy` module.
     */
    private function enable(array $giphy = []): void
    {
        $this->saveKey($giphy);
        $this->switchGifs(true);
    }

    /**
     * @param array<string, string> $giphy Other values of the `giphy` module.
     */
    private function saveKey(array $giphy = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['giphy' => $giphy + ['apiKey' => self::KEY, 'searchUrl' => '', 'trendingUrl' => '']]);
    }

    private function switchGifs(bool $on): void
    {
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['comments' => ['allowGif' => $on]]);
    }

    /**
     * Every Giphy request gets this fixture as its body.
     */
    private function answerWith(string $fixture, int $status = 200): void
    {
        $this->answer = [
            'headers' => ['content-type' => 'application/json'],
            'body' => (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/giphy/' . $fixture),
            'response' => ['code' => $status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * The transient expires in about $seconds.
     */
    private function assertTtl(string $name, int $seconds): void
    {
        $this->assertIsArray(get_transient($name), $name);
        $timeout = (int) get_option('_transient_timeout_' . $name);
        $this->assertEqualsWithDelta(time() + $seconds, $timeout, 5, $name);
    }

    /**
     * Rows of the rate events table.
     */
    private function rateEventRows(): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare('SELECT COUNT(*) FROM %i', $this->db()->prefix . TableRegistry::RATE_EVENTS)
        );
    }
}
