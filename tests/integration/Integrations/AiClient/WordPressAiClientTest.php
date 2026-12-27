<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\AiClient;

use Error;
use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Domain\Moderation\Llm\AiRequest;
use Quelora\Comments\Domain\Moderation\Llm\AiUnavailable;
use Quelora\Comments\Domain\Moderation\Llm\VerdictFormat;
use Quelora\Comments\Domain\Moderation\ModerationFailure;
use Quelora\Comments\Integrations\AiClient\WordPressAiClient;
use RuntimeException;
use Throwable;
use WordPress\AiClient\Common\Exception\TokenLimitReachedException;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WP_UnitTestCase;

/**
 * The plugin's one way to a language model (WordPress.org review of 2026-12-27): WordPress's own AI Client, here the
 * real one of the WordPress under test, with a provider that lives in the tests registered as a provider plugin
 * registers its own (FakeAiProvider). What reaches the provider's model, what comes back, and the states in which
 * nothing is sent.
 */
final class WordPressAiClientTest extends WP_UnitTestCase
{
    private const PROMPT = 'Judge "A private comment"';

    public function set_up(): void
    {
        parent::set_up();
        FakeAiProvider::install();
        if (!FakeAiProvider::available()) {
            $this->markTestSkipped(FakeAiProvider::ABSENT);
        }
    }

    public function tear_down(): void
    {
        FakeAiProvider::reset();
        parent::tear_down();
    }

    /**
     * @param list<string> $models
     */
    private static function request(array $models = [], float $timeout = 2.5): AiRequest
    {
        return new AiRequest(self::PROMPT, VerdictFormat::INSTRUCTION, VerdictFormat::schema(), 321, $timeout, $models);
    }

    public function test_a_request_reaches_the_sites_provider_with_the_verdict_format_and_the_timeout(): void
    {
        FakeAiProvider::answers('{"verdict":"Comment Rejected","reason":"Insults."}', [40, 9, 49]);
        $client = new WordPressAiClient();

        $this->assertSame(AiClient::READY, $client->state(self::request()));
        $this->assertSame([], FakeAiProvider::$requests, 'Asking whether it can answer sends nothing.');
        $reply = $client->generate(self::request());

        $this->assertSame('{"verdict":"Comment Rejected","reason":"Insults."}', $reply->text);
        $this->assertSame(FakeAiProvider::NAME, $reply->provider);
        $this->assertSame(FakeAiProvider::MODEL, $reply->model);
        $this->assertSame([40, 9, 49], [$reply->promptTokens, $reply->completionTokens, $reply->totalTokens]);
        $this->assertSame('', $reply->problem);
        $this->assertSame(
            [
                [
                    'model' => FakeAiProvider::MODEL,
                    'prompt' => self::PROMPT,
                    'instruction' => VerdictFormat::INSTRUCTION,
                    'maxTokens' => 321,
                    'mimeType' => 'application/json',
                    'schema' => VerdictFormat::schema(),
                    'timeout' => 2.5,
                ],
            ],
            FakeAiProvider::$requests
        );
    }

    public function test_the_timeout_is_the_requests_whatever_the_ai_clients_default_is(): void
    {
        FakeAiProvider::answers();
        add_filter('wp_ai_client_default_request_timeout', static fn (): float => 120.0);

        (new WordPressAiClient())->generate(self::request([], 4.0));

        $this->assertSame(4.0, FakeAiProvider::$requests[0]['timeout']);
    }

    public function test_a_preferred_model_is_used_when_the_site_has_it(): void
    {
        FakeAiProvider::answers();
        $client = new WordPressAiClient();

        $preferred = $client->generate(self::request(['not-a-model-of-the-site', FakeAiProvider::OTHER_MODEL]));
        $unknown = $client->generate(self::request(['not-a-model-of-the-site']));

        $this->assertSame(FakeAiProvider::OTHER_MODEL, $preferred->model);
        $this->assertSame(FakeAiProvider::MODEL, $unknown->model, 'The AI Client chooses among the site\'s models.');
        $this->assertSame(AiClient::READY, $client->state(self::request(['not-a-model-of-the-site'])));
    }

    public function test_an_answer_without_text_is_a_reply_with_its_tokens_and_a_problem(): void
    {
        FakeAiProvider::answers(null, [30, 200, 230]);

        $reply = (new WordPressAiClient())->generate(self::request());

        $this->assertNull($reply->text);
        $this->assertSame('the answer has no text', $reply->problem);
        $this->assertSame(230, $reply->totalTokens);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sitesWithoutAModel(): iterable
    {
        yield 'no provider is set up' => ['configured'];
        yield 'the provider has no model that generates text' => ['textGeneration'];
        yield 'the provider has no model that answers JSON' => ['jsonOutput'];
    }

    /**
     * @dataProvider sitesWithoutAModel
     */
    public function test_without_a_provider_with_text_generation_nothing_is_sent(string $missing): void
    {
        FakeAiProvider::answers();
        FakeAiProvider::${$missing} = false;
        $client = new WordPressAiClient();

        $this->assertSame(AiClient::NO_PROVIDER, $client->state(self::request()));
        $this->assertSame(AiClient::NO_PROVIDER, self::unavailable($client));
        $this->assertSame([], FakeAiProvider::$requests);
    }

    public function test_ai_turned_off_on_the_site_sends_nothing(): void
    {
        FakeAiProvider::answers();
        add_filter('wp_supports_ai', '__return_false');
        $client = new WordPressAiClient();

        $this->assertFalse(WordPressAiClient::present());
        $this->assertSame(AiClient::DISABLED, $client->state(self::request()));
        $this->assertSame(AiClient::DISABLED, self::unavailable($client));
        $this->assertSame([], FakeAiProvider::$requests);
    }

    public function test_a_prompt_the_site_prevents_sends_nothing(): void
    {
        FakeAiProvider::answers();
        add_filter('wp_ai_client_prevent_prompt', '__return_true');
        $client = new WordPressAiClient();

        $this->assertTrue(WordPressAiClient::present(), 'The cheap check asks no filter of the AI Client.');
        $this->assertSame(AiClient::PREVENTED, $client->state(self::request()));
        $this->assertSame(AiClient::PREVENTED, self::unavailable($client));
        $this->assertSame([], FakeAiProvider::$requests);

        // Without a provider the filter is not what is missing.
        FakeAiProvider::$configured = false;
        $this->assertSame(AiClient::NO_PROVIDER, $client->state(self::request()));
    }

    public function test_a_prompt_prevented_only_when_it_is_sent_is_not_a_failure(): void
    {
        FakeAiProvider::answers();
        $asked = 0;
        // The filter lets the question "is it supported?" through and prevents the request itself.
        add_filter('wp_ai_client_prevent_prompt', static function () use (&$asked): bool {
            return ++$asked > 1;
        });

        $this->assertSame(AiClient::PREVENTED, self::unavailable(new WordPressAiClient()));
        $this->assertSame([], FakeAiProvider::$requests);
    }

    /**
     * What a provider throws, and how it is told: one of the texts, where the WordPress under test decides which.
     *
     * @return iterable<string, array{Throwable, list<string>}>
     */
    public static function failures(): iterable
    {
        if (!FakeAiProvider::available()) {
            // The exceptions are the AI Client's own: without it the test is skipped (set_up) and builds none.
            yield 'no AI Client in this WordPress' => [new RuntimeException('Unused'), []];

            return;
        }
        $secret = 'sk-secret-of-the-connector A private comment';
        yield 'the provider refuses the credentials' => [
            new ClientException('Unauthorized (401): ' . $secret, 401),
            ['WordPress AI Client: the provider refused the request (HTTP 401).'],
        ];
        yield 'the provider limits the rate' => [
            new ClientException('Too many requests: ' . $secret, 429),
            ['WordPress AI Client: the provider refused the request (HTTP 429).'],
        ];
        yield 'the provider fails' => [
            new ServerException('Bad gateway: ' . $secret, 502),
            ['WordPress AI Client: the provider failed (HTTP 502).'],
        ];
        yield 'the provider does not answer in time' => [
            new NetworkException('cURL error 28: Operation timed out: ' . $secret),
            ['WordPress AI Client: the provider did not answer (network error or timeout).'],
        ];
        yield 'the answer is longer than the token limit' => [
            new TokenLimitReachedException('Token limit reached: ' . $secret, 321),
            ['WordPress AI Client: the token limit was reached.'],
        ];
        yield 'any other exception of the provider' => [
            new RuntimeException('Unexpected: ' . $secret),
            ['WordPress AI Client: the request failed (prompt_builder_error).'],
        ];
        // WordPress 7.0 and 7.1 let a PHP Error of the provider through, and the plugin tells its class; from 7.2
        // the AI Client catches it as it does an exception.
        yield 'a PHP error of the provider' => [
            new Error('Call to undefined method: ' . $secret),
            [
                'WordPress AI Client: the request failed (Error).',
                'WordPress AI Client: the request failed (prompt_builder_error).',
            ],
        ];
    }

    /**
     * @dataProvider failures
     *
     * @param list<string> $told
     */
    public function test_a_failing_provider_is_a_failure_told_without_its_message(Throwable $thrown, array $told): void
    {
        FakeAiProvider::answers($thrown);

        try {
            (new WordPressAiClient())->generate(self::request());
            $this->fail('No failure.');
        } catch (ModerationFailure $failure) {
            $this->assertContains($failure->getMessage(), $told);
        }
        $this->assertCount(1, FakeAiProvider::$requests, 'The provider was asked: it is a failure, not an absence.');
    }

    public function test_the_ai_client_is_present_and_its_connectors_screen_is_the_one_core_registers(): void
    {
        $this->assertTrue(WordPressAiClient::present());
        $this->assertSame(admin_url('options-connectors.php'), WordPressAiClient::connectorsUrl());
        $this->assertFileExists(ABSPATH . 'wp-admin/options-connectors.php');
    }

    /**
     * The state a request is refused with.
     */
    private static function unavailable(WordPressAiClient $client): string
    {
        try {
            $client->generate(self::request());
        } catch (AiUnavailable $unavailable) {
            return $unavailable->state();
        }

        return 'answered';
    }
}
