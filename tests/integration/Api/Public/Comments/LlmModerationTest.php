<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use Throwable;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WP_REST_Response;

/**
 * AI moderation of new comments and edits through the public API (specs/services.md §6, decisions D23, D24). The
 * model is asked through WordPress's own AI Client (WordPress.org review of 2026-12-27), the real one of the
 * WordPress under test, with a provider that lives in the tests (FakeAiProvider): nothing reaches the network, and a
 * request to any address fails the test.
 *
 * A rejected comment is refused with the model's reason (specs/public-api.md §5.0 row 8); a provider without a
 * verdict accepts the comment (fail open) or, with `failClosed`, refuses it with `Error analyzing moderation`; the
 * post's own rules follow the site's prompt; every answered request counts its tokens for the day. Where nothing
 * can answer (no provider set up, AI turned off, the prompt prevented) the comment passes unchecked: it is not a
 * failure, so nothing is logged and `failClosed` does not apply.
 */
final class LlmModerationTest extends CommentsTestCase
{
    private const PROMPT = 'Review "{text}" and answer Comment Approved or Comment Rejected.';

    private const REJECTED = '{"verdict":"Comment Rejected","reason":"The comment insults another reader."}';

    /** @var list<string> The addresses the plugin asked over HTTP: none is expected. */
    private array $http = [];

    /** @var list<string> The services reported as called (ExternalSpend). */
    private array $calls = [];

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'refuseHttp'], 10, 3);
        add_action(ExternalSpend::ACTION, [$this, 'recordCall']);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-llm-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        // The post asks for moderation, with no toxicity filter and no rules of its own.
        $this->configurePost('{"moderation":{"enable_content_moderation":true,"moderation_prompt":""}}');
        FakeAiProvider::answers();
        if (!FakeAiProvider::available()) {
            $this->markTestSkipped(FakeAiProvider::ABSENT);
        }
    }

    public function tear_down(): void
    {
        FakeAiProvider::reset();
        ini_set('error_log', $this->previousLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
        parent::tear_down();
    }

    /**
     * The `pre_http_request` filter: records the address and answers nothing useful.
     *
     * @param false|array<string, mixed>|\WP_Error $preempt
     * @param array<string, mixed>                 $args
     */
    public function refuseHttp(mixed $preempt, array $args, string $url): \WP_Error
    {
        $this->http[] = $url;

        return new \WP_Error('http_request_failed', 'The tests answer no HTTP request.');
    }

    /**
     * The ExternalSpend action: a service was called.
     */
    public function recordCall(string $service): void
    {
        $this->calls[] = $service;
    }

    public function test_a_rejected_comment_is_refused_with_the_models_reason(): void
    {
        $this->saveModeration();
        FakeAiProvider::answers(self::REJECTED);
        $posts = $this->postComments();

        $response = $this->create('You are a fool');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['message' => 'The comment insults another reader.'], $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertSame(
            [
                [
                    'model' => FakeAiProvider::MODEL,
                    'prompt' => 'Review "You are a fool" and answer Comment Approved or Comment Rejected.',
                    'instruction' => VerdictFormat::INSTRUCTION,
                    'maxTokens' => 1000,
                    'mimeType' => 'application/json',
                    'schema' => VerdictFormat::schema(),
                    'timeout' => 5.0,
                ],
            ],
            FakeAiProvider::$requests
        );
        $this->assertSame([], $this->http, 'The plugin contacts no AI service of its own.');
    }

    public function test_an_approved_comment_is_stored(): void
    {
        $this->saveModeration();

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status());
        $this->assertCount(1, FakeAiProvider::$requests);
        $this->assertSame([], $this->http);
    }

    public function test_the_sites_options_reach_the_ai_client(): void
    {
        $this->saveModeration([
            'configJson' => ['model' => FakeAiProvider::OTHER_MODEL, 'max_tokens' => 250, 'timeout' => 60000],
        ]);

        $this->create('A perfectly friendly text');

        $request = FakeAiProvider::$requests[0];
        $this->assertSame(FakeAiProvider::OTHER_MODEL, $request['model'], 'The preferred model, which the site has.');
        $this->assertSame(250, $request['maxTokens']);
        $this->assertSame(10.0, $request['timeout'], 'A visitor never waits longer than ten seconds.');
    }

    public function test_the_posts_rules_are_appended_to_the_site_prompt(): void
    {
        $this->saveModeration();
        $this->configurePost(
            '{"moderation":{"enable_content_moderation":true,"moderation_prompt":"No links to shops."}}'
        );

        $this->create('A perfectly friendly text');

        $this->assertSame(
            "Review \"A perfectly friendly text\" and answer Comment Approved or Comment Rejected.\n"
            . 'Additional rules for this article: No links to shops.',
            FakeAiProvider::$requests[0]['prompt']
        );
    }

    /**
     * @return iterable<string, array{string|Throwable|null}>
     */
    public static function noVerdicts(): iterable
    {
        if (!FakeAiProvider::available()) {
            // The exceptions are the AI Client's own: without it the tests are skipped (set_up) and build none.
            yield 'no AI Client in this WordPress' => [null];

            return;
        }
        yield 'timeout' => [new NetworkException('cURL error 28: Operation timed out. sk-connector-secret')];
        yield 'HTTP error' => [new ClientException('Unauthorized (401): sk-connector-secret', 401)];
        yield 'answer that is not a verdict' => ['The comment looks fine to me.'];
        yield 'answer without text' => [null];
    }

    /**
     * @dataProvider noVerdicts
     */
    public function test_without_a_verdict_the_comment_is_accepted_by_default(string|Throwable|null $answer): void
    {
        $this->saveModeration();
        FakeAiProvider::answers($answer);

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('LLM moderation gave no verdict, comment accepted. ', $log);
        $this->assertStringNotContainsString('sk-connector-secret', $log);
        $this->assertStringNotContainsString('Private words', $log);
    }

    /**
     * @dataProvider noVerdicts
     */
    public function test_without_a_verdict_a_site_that_fails_closed_refuses_the_comment(
        string|Throwable|null $answer
    ): void {
        $this->saveModeration(['failClosed' => true]);
        FakeAiProvider::answers($answer);
        $posts = $this->postComments();

        $response = $this->create('Private words of an author');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['message' => 'Error analyzing moderation'], $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertStringContainsString(
            'LLM moderation gave no verdict, comment refused. ',
            (string) file_get_contents($this->log)
        );
        $this->assertCount(1, FakeAiProvider::$requests, 'A failed request is not sent again.');
    }

    /**
     * @return iterable<string, array{callable(): void}>
     */
    public static function sitesWhereNothingCanAnswer(): iterable
    {
        yield 'no AI provider is set up' => [
            static function (): void {
                FakeAiProvider::$configured = false;
            },
        ];
        yield 'the provider has no model that generates text' => [
            static function (): void {
                FakeAiProvider::$textGeneration = false;
            },
        ];
        yield 'AI is turned off on the site' => [
            static function (): void {
                add_filter('wp_supports_ai', '__return_false');
            },
        ];
        yield 'the site prevents the prompt' => [
            static function (): void {
                add_filter('wp_ai_client_prevent_prompt', '__return_true');
            },
        ];
    }

    /**
     * @dataProvider sitesWhereNothingCanAnswer
     *
     * @param callable(): void $arrange
     */
    public function test_where_nothing_can_answer_the_comment_passes_unchecked_even_failing_closed(
        callable $arrange
    ): void {
        $this->saveModeration(['failClosed' => true]);
        $arrange();

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $this->assertSame([], FakeAiProvider::$requests);
        $this->assertSame('', (string) file_get_contents($this->log), 'Not a failure: nothing is logged.');
        $this->assertSame([], $this->calls, 'Nothing was sent: no call is counted.');
        $this->assertFalse(get_option(OptionNames::TOKEN_USAGE));
    }

    public function test_every_request_sent_counts_as_one_call_answered_or_not(): void
    {
        $this->saveModeration();
        $this->create('A perfectly friendly text');
        FakeAiProvider::answers(new NetworkException('cURL error 28'));
        $this->create('Another friendly text');

        $this->assertSame([ExternalSpend::MODERATION, ExternalSpend::MODERATION], $this->calls);
        $this->assertCount(2, FakeAiProvider::$requests);
    }

    public function test_every_answered_request_counts_its_tokens_for_the_day(): void
    {
        $this->saveModeration();
        FakeAiProvider::answers(FakeAiProvider::APPROVED, [200, 12, 212]);
        $this->create('A perfectly friendly text');
        FakeAiProvider::answers(self::REJECTED, [220, 14, 234]);
        $this->create('You are a fool');
        FakeAiProvider::answers(new ClientException('Unauthorized', 401));
        $this->create('Another friendly text');

        $day = gmdate('Y-m-d', intdiv($this->clock->now, 1000));
        $this->assertSame(
            [$day => [FakeAiProvider::NAME . "\t" . FakeAiProvider::MODEL . "\tmoderation" => [420, 26, 446, 2]]],
            get_option(OptionNames::TOKEN_USAGE),
            'Under the provider and the model that answered, as the AI Client names them.'
        );
        $this->assertContains($this->autoload(OptionNames::TOKEN_USAGE), ['off', 'no'], 'Not autoloaded.');
    }

    public function test_a_post_without_content_moderation_or_a_site_with_the_module_off_asks_nothing(): void
    {
        $this->saveModeration(['enabled' => false]);
        $this->assertSame(201, $this->create('First text')->get_status());

        $this->saveModeration();
        $this->configurePost('{"moderation":{"enable_content_moderation":false}}');
        FakeAiProvider::answers(self::REJECTED);
        $this->assertSame(201, $this->create('Second text')->get_status());

        $this->assertSame([], FakeAiProvider::$requests);
    }

    public function test_edits_are_moderated_after_their_permission_is_checked(): void
    {
        $this->saveModeration();
        $this->fresh('COMMENT_ID');
        FakeAiProvider::answers(self::REJECTED);

        $refused = $this->send('comments/edit');

        $this->assertSame(500, $refused->status);
        $this->assertEquals((object) ['message' => 'The comment insults another reader.'], $refused->body);
        $this->assertCount(1, FakeAiProvider::$requests);

        // Edits turned off: refused before the model is asked (specs/services.md §6.3, "Order defect").
        $this->configurePost('{"moderation":{"enable_content_moderation":true},"editing":{"allow_edits":false}}');
        $closed = $this->send('comments/edit');

        $this->assertSame(403, $closed->status);
        $this->assertEquals((object) ['message' => 'Editing comments is not allowed for this post.'], $closed->body);
        $this->assertCount(1, FakeAiProvider::$requests);
    }

    /**
     * Saves the module turned on, as the settings screen does: no provider and no key, which are the site's in
     * Settings → Connectors.
     *
     * @param array<string, mixed> $over
     */
    private function saveModeration(array $over = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => $over + [
                'enabled' => true,
                'prompt' => self::PROMPT,
                'configJson' => ['max_tokens' => 1000, 'timeout' => 5000],
                'failClosed' => false,
            ],
        ]);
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
