<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Decision D88: without a persistent object cache, comment edits and refused comments, which create no row but may
 * have the site pay a provider, are counted in the rate events table and refused with the original's 429 at the
 * limits the object cache applies; a stored comment is counted by its row only. With a persistent object cache the
 * object cache counts, as before, and the table is not touched.
 *
 * The toxicity provider (Perspective's recorded answers, served by `pre_http_request`) stands for every provider of
 * the pipeline: the requests it receives are the calls the site pays for.
 */
final class RateEventsTest extends CommentsTestCase
{
    private const STRICT = 'Too many requests. Please slow down. [Strict]';

    private const GLOBAL = 'Too many requests. Please try again later. [Global]';

    /** @var list<string> URLs of the provider requests. */
    private array $requests = [];

    private string $fixture = 'perspective-polite.json';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'toxicity' => [
                'enabled' => true,
                'provider' => 'Perspective',
                'providerDetails' => [
                    'Perspective' => ['apiKey' => 'test-perspective-key', 'url' => ''],
                    'Detoxifi' => ['apiKey' => '', 'url' => ''],
                ],
            ],
        ]);
        // Past the windows of the scenario's own rows (user 1 liked a reply "now"), on a window boundary.
        $this->clock->advance(120000);
        $this->fresh('COMMENT_ID');
    }

    /**
     * The `pre_http_request` filter: records the request and answers with the current fixture.
     *
     * @param false|array<string, mixed> $preempt
     * @param array<string, mixed>       $args
     * @return array<string, mixed>
     */
    public function answerProvider(mixed $preempt, array $args, string $url): array
    {
        $this->requests[] = $url;

        return [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/toxicity/' . $this->fixture),
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }

    public function test_without_a_persistent_cache_an_edit_loop_is_refused_at_the_strict_limit(): void
    {
        $this->assertNoPersistentCache();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(200, $this->edit('Edited text ' . $i)->get_status(), 'Edit ' . $i);
        }

        $served = $this->serve('PATCH', $this->editPath(), $this->auth());

        $this->assertSame(429, $served['status']);
        $this->assertSame(self::STRICT, $served['body']);
        $this->assertSame('text/plain; charset=utf-8', $served['headers']['Content-Type']);
        $this->assertSame('10', $served['headers']['RateLimit-Limit']);
        $this->assertCount(10, $this->requests, 'The refused edit never reached the provider.');
        $this->assertSame(10, $this->events(Limiter::STRICT));
        $this->assertSame(10, $this->events(Limiter::GLOBAL));
        $this->assertSame(2, $this->tableRows(), 'One row per limiter and window.');

        $this->clock->advance(2000);
        $this->assertSame(200, $this->edit('Edited in the next window')->get_status());
    }

    public function test_without_a_persistent_cache_a_refused_comment_loop_is_refused_at_the_strict_limit(): void
    {
        $this->fixture = 'perspective-toxic.json';
        $comments = $this->postComments();
        for ($i = 1; $i <= 10; ++$i) {
            $response = $this->create('Synthetic toxic text ' . $i);
            $this->assertSame(500, $response->get_status(), 'Comment ' . $i);
        }

        $response = $this->create('Synthetic toxic text 11');

        $this->assertSame(429, $response->get_status());
        $this->assertSame(self::STRICT, $response->get_data());
        $this->assertCount(10, $this->requests);
        $this->assertSame($comments, $this->postComments(), 'Nothing was stored.');
        $this->assertSame(10, $this->events(Limiter::STRICT));
    }

    public function test_a_stored_comment_counts_by_its_row_and_a_refused_one_by_its_event(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(201, $this->create('A friendly text ' . $i)->get_status());
        }
        $this->assertSame(0, $this->tableRows(), 'A stored comment writes no event.');
        $this->fixture = 'perspective-toxic.json';
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(500, $this->create('Synthetic toxic text ' . $i)->get_status());
        }

        $this->assertSame(429, $this->create('One more')->get_status(), 'Five rows and five events.');
        $this->assertSame(5, $this->events(Limiter::STRICT));
    }

    public function test_without_a_persistent_cache_the_global_limiter_counts_a_minute_of_events(): void
    {
        $window = RateWindow::current(Limiter::named(Limiter::GLOBAL), $this->actor(), $this->clock->now);
        $this->db()->insert(
            $this->table(TableRegistry::RATE_EVENTS),
            ['bucket' => $window->bucket, 'window_start' => $window->start, 'event_count' => 600]
        );

        $response = $this->edit('One edit too many');

        $this->assertSame(429, $response->get_status());
        $this->assertSame(self::GLOBAL, $response->get_data());
        $this->assertSame([], $this->requests);
    }

    public function test_a_captcha_refusal_is_counted(): void
    {
        $refusal = new class () implements CaptchaCheck {
            public int $asked = 0;

            public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
            {
                ++$this->asked;

                return new WP_REST_Response(['message' => 'Captcha verification failed.'], 403);
            }
        };
        $this->captcha = $refusal;
        $this->newRequest();
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(403, $this->create('Hello ' . $i)->get_status());
        }

        $this->assertSame(429, $this->create('Hello again')->get_status());
        $this->assertSame(10, $refusal->asked, 'The captcha provider is not asked once the limit is reached.');
        $this->assertSame(10, $this->events(Limiter::STRICT));
    }

    public function test_with_a_persistent_cache_the_table_is_untouched(): void
    {
        $this->usePersistentCache();
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(200, $this->edit('Edited text ' . $i)->get_status());
        }
        $this->fixture = 'perspective-toxic.json';
        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame(500, $this->create('Synthetic toxic text ' . $i)->get_status());
        }

        $this->assertSame(429, $this->create('One more')->get_status(), 'The object cache counts per address.');
        $this->assertSame(0, $this->tableRows());
    }

    /**
     * Edits user 1's fresh comment.
     */
    private function edit(string $text): WP_REST_Response
    {
        return $this->dispatch('PATCH', $this->editPath(), $this->auth(), ['text' => $text]);
    }

    private function editPath(): string
    {
        return '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/edit';
    }

    /**
     * Creates a comment as user 1 on the scenario's post.
     */
    private function create(string $text): WP_REST_Response
    {
        return $this->dispatch('POST', '/comments/' . $this->post->entity . '/comment', $this->auth(), [
            'text' => $text,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer ' . $this->user1['token']];
    }

    private function actor(): string
    {
        return 'author:' . $this->user1['profile']->author;
    }

    /**
     * User 1's events in the current window of a limiter.
     */
    private function events(string $limiter): int
    {
        $window = RateWindow::current(Limiter::named($limiter), $this->actor(), $this->clock->now);

        return (int) $this->db()->get_var($this->db()->prepare(
            'SELECT event_count FROM %i WHERE bucket = %s AND window_start = %d',
            $this->table(TableRegistry::RATE_EVENTS),
            $window->bucket,
            $window->start
        ));
    }

    private function tableRows(): int
    {
        return (int) $this->db()->get_var(
            $this->db()->prepare('SELECT COUNT(*) FROM %i', $this->table(TableRegistry::RATE_EVENTS))
        );
    }
}
