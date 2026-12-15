<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;
use WP_REST_Response;

/**
 * LLM moderation of new comments and edits through the public API (specs/services.md §6, decisions D23, D24), with
 * the providers' recorded answers (tests/fixtures/llm/) served by `pre_http_request`: nothing reaches the network.
 *
 * A rejected comment is refused with the model's reason (specs/public-api.md §5.0 row 8); a provider without a
 * verdict accepts the comment (fail open) or, with `failClosed`, refuses it with `Error analyzing moderation`; the
 * post's own rules follow the site's prompt; every answered request counts its tokens for the day.
 */
final class LlmModerationTest extends CommentsTestCase
{
    private const KEY = 'test-openai-key';

    private const PROMPT = 'Review "{text}" and answer Comment Approved or Comment Rejected.';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error The answer every provider request gets. */
    private array|WP_Error $answer = [];

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-llm-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        // The post asks for moderation, with no toxicity filter and no rules of its own.
        $this->configurePost('{"moderation":{"enable_content_moderation":true,"moderation_prompt":""}}');
        $this->answerWith('openai-approved.json');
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
    public function answerProvider(mixed $preempt, array $args, string $url): array|WP_Error
    {
        $this->requests[] = ['url' => $url, 'args' => $args];

        return $this->answer;
    }

    public function test_a_rejected_comment_is_refused_with_the_models_reason(): void
    {
        $this->saveModeration();
        $this->answerWith('openai-rejected.json');
        $posts = $this->postComments();

        $response = $this->create('You are a fool');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['message' => 'The comment insults another reader.'], $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('https://api.openai.com/v1/chat/completions', $request['url']);
        $this->assertSame('Bearer ' . self::KEY, $request['args']['headers']['Authorization']);
        $this->assertEquals(5.0, $request['args']['timeout']);
        $body = json_decode((string) $request['args']['body'], true);
        $this->assertSame('gpt-6-luna', $body['model']);
        $this->assertSame('system', $body['messages'][0]['role']);
        $this->assertSame(
            ['role' => 'user', 'content' => 'Review "You are a fool" and answer Comment Approved or Comment Rejected.'],
            $body['messages'][1]
        );
    }

    public function test_an_approved_comment_is_stored(): void
    {
        $this->saveModeration();

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status());
        $this->assertCount(1, $this->requests);
    }

    public function test_the_posts_rules_are_appended_to_the_site_prompt(): void
    {
        $this->saveModeration();
        $this->configurePost(
            '{"moderation":{"enable_content_moderation":true,"moderation_prompt":"No links to shops."}}'
        );

        $this->create('A perfectly friendly text');

        $body = json_decode((string) $this->requests[0]['args']['body'], true);
        $this->assertSame(
            "Review \"A perfectly friendly text\" and answer Comment Approved or Comment Rejected.\n"
            . 'Additional rules for this article: No links to shops.',
            $body['messages'][1]['content']
        );
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'timeout' => [null, 0];
        yield 'HTTP error' => ['openai-error-401.json', 401];
        yield 'answer that is not a verdict' => ['openai-prose.json', 200];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function test_without_a_verdict_the_comment_is_accepted_by_default(?string $fixture, int $status): void
    {
        $this->saveModeration();
        $this->answerWithFailure($fixture, $status);

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('LLM moderation gave no verdict, comment accepted. OpenAI: ', $log);
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('Private words', $log);
    }

    /**
     * @dataProvider noVerdicts
     */
    public function test_without_a_verdict_a_site_that_fails_closed_refuses_the_comment(
        ?string $fixture,
        int $status
    ): void {
        $this->saveModeration(['failClosed' => true]);
        $this->answerWithFailure($fixture, $status);
        $posts = $this->postComments();

        $response = $this->create('Private words of an author');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['message' => 'Error analyzing moderation'], $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertStringContainsString(
            'LLM moderation gave no verdict, comment refused. OpenAI: ',
            (string) file_get_contents($this->log)
        );
    }

    public function test_a_rate_limited_request_is_retried_once(): void
    {
        $this->saveModeration();
        $this->answerWith('openai-error-429.json', 429);

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status(), 'Fail open after the retry.');
        $this->assertCount(2, $this->requests);
        $this->assertLessThanOrEqual(4.5, $this->requests[1]['args']['timeout']);
    }

    public function test_every_answered_request_counts_its_tokens_for_the_day(): void
    {
        $this->saveModeration();
        $this->create('A perfectly friendly text');
        $this->answerWith('openai-rejected.json');
        $this->create('You are a fool');
        $this->answerWith('openai-error-500.json', 500);
        $this->create('Another friendly text');

        $day = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->assertSame(
            [$day => ["OpenAI\tgpt-6-luna\tmoderation" => [420, 26, 446, 2]]],
            get_option(OptionNames::TOKEN_USAGE)
        );
        $this->assertContains($this->autoload(OptionNames::TOKEN_USAGE), ['off', 'no'], 'Not autoloaded.');
    }

    public function test_a_post_without_content_moderation_or_a_site_without_key_asks_nothing(): void
    {
        $this->saveModeration(['apiKey' => '']);
        $this->assertSame(201, $this->create('First text')->get_status());

        $this->saveModeration();
        $this->configurePost('{"moderation":{"enable_content_moderation":false}}');
        $this->answerWith('openai-rejected.json');
        $this->assertSame(201, $this->create('Second text')->get_status());

        $this->assertSame([], $this->requests);
    }

    public function test_edits_are_moderated_after_their_permission_is_checked(): void
    {
        $this->saveModeration();
        $this->fresh('COMMENT_ID');
        $this->answerWith('openai-rejected.json');

        $refused = $this->send('comments/edit');

        $this->assertSame(500, $refused->status);
        $this->assertEquals((object) ['message' => 'The comment insults another reader.'], $refused->body);
        $this->assertCount(1, $this->requests);

        // Edits turned off: refused before the provider is asked (specs/services.md §6.3, "Order defect").
        $this->configurePost('{"moderation":{"enable_content_moderation":true},"editing":{"allow_edits":false}}');
        $closed = $this->send('comments/edit');

        $this->assertSame(403, $closed->status);
        $this->assertEquals((object) ['message' => 'Editing comments is not allowed for this post.'], $closed->body);
        $this->assertCount(1, $this->requests);
    }

    /**
     * Saves an enabled OpenAI configuration with its key, as the settings screen does.
     *
     * @param array<string, mixed> $over
     */
    private function saveModeration(array $over = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => $over + [
                'enabled' => true,
                'provider' => 'OpenAI',
                'apiKey' => self::KEY,
                'prompt' => self::PROMPT,
                'configJson' => ['model' => 'gpt-6-luna', 'timeout' => 5000],
                'failClosed' => false,
            ],
        ]);
    }

    /**
     * Answers every provider request with a recorded body.
     */
    private function answerWith(string $fixture, int $status = 200): void
    {
        $this->answer = [
            'headers' => ['content-type' => 'application/json'],
            'body' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/llm/' . $fixture),
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * Answers a recorded failure, or a timeout when there is no fixture.
     */
    private function answerWithFailure(?string $fixture, int $status): void
    {
        if (null === $fixture) {
            $this->answer = new WP_Error(
                'http_request_failed',
                'cURL error 28: Operation timed out after 5000 milliseconds with 0 bytes received'
            );

            return;
        }
        $this->answerWith($fixture, $status);
    }

    /**
     * An option's autoload flag as stored.
     */
    private function autoload(string $option): string
    {
        global $wpdb;

        return (string) $wpdb->get_var(
            $wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option)
        );
    }

    /**
     * Creates a comment as user 1 on the scenario's post.
     */
    private function create(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
    }
}
