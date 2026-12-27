<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WP_Error;

/**
 * S4 `POST /client/moderation` (specs/admin-api.md S4) through WordPress's own AI Client (WordPress.org review of
 * 2026-12-27), the real one of the WordPress under test, with a provider that lives in the tests (FakeAiProvider):
 * the test answers the model's verdict and reason for the form's settings, sends no key (the form has none and one
 * a client sends reaches nobody), says what went wrong when there is no verdict, says so when nothing can answer,
 * and counts the tokens.
 */
final class ProviderTestsModerationTest extends AdminRoutesTestCase
{
    /** @var list<string> The addresses asked over HTTP: none is expected. */
    private array $http = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'refuseHttp'], 10, 3);
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => [
                'enabled' => true,
                'prompt' => 'Saved prompt: {text}',
                'configJson' => ['timeout' => 3000],
            ],
        ]);
        $this->logIn('administrator');
        FakeAiProvider::answers();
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
     * The `pre_http_request` filter: records the address and answers nothing useful.
     *
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     */
    public function refuseHttp(mixed $preempt, array $args, string $url): WP_Error
    {
        $this->http[] = $url;

        return new WP_Error('http_request_failed', 'The tests answer no HTTP request.');
    }

    public function test_the_test_answers_the_models_verdict_for_the_forms_settings(): void
    {
        FakeAiProvider::answers('{"verdict":"Comment Rejected","reason":"The comment attacks another reader."}');

        $response = $this->call('POST', '/client/moderation', [
            'cid' => 'local',
            'text' => 'Synthetic rude comment',
            // A provider and a key, as an earlier version's form sent them: they choose and reach nothing.
            'config' => ['provider' => 'Gemini', 'apiKey' => 'typed-key-of-an-earlier-form'] + $this->form(),
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            ['success' => true, 'isApproved' => false, 'reason' => 'The comment attacks another reader.'],
            $this->body($response)
        );
        $this->assertCount(1, FakeAiProvider::$requests);
        $request = FakeAiProvider::$requests[0];
        $this->assertSame('Is "Synthetic rude comment" acceptable?', $request['prompt']);
        $this->assertSame(5.0, $request['timeout']);
        $this->assertSame(FakeAiProvider::MODEL, $request['model']);
        $this->assertStringNotContainsString('typed-key', (string) wp_json_encode(FakeAiProvider::$requests));
        $this->assertSame([], $this->http, 'The plugin contacts no AI service of its own.');
    }

    public function test_an_approval_answers_the_verdict_and_the_tokens_are_counted(): void
    {
        FakeAiProvider::answers(FakeAiProvider::APPROVED, [208, 12, 220]);

        $response = $this->call('POST', '/client/moderation', ['text' => 'Hello', 'config' => $this->form()]);

        $this->assertSame(
            ['success' => true, 'isApproved' => true, 'reason' => 'Comment Approved'],
            $this->body($response)
        );
        $days = get_option(OptionNames::TOKEN_USAGE);
        $this->assertIsArray($days);
        $this->assertSame(
            [[FakeAiProvider::NAME . "\t" . FakeAiProvider::MODEL . "\tmoderation" => [208, 12, 220, 1]]],
            array_values($days)
        );
    }

    public function test_without_settings_in_the_body_the_saved_ones_are_tested(): void
    {
        $response = $this->call('POST', '/client/moderation', ['text' => 'Hello']);

        $this->assertSame(
            ['success' => true, 'isApproved' => true, 'reason' => 'Comment Approved'],
            $this->body($response)
        );
        $this->assertSame('Saved prompt: Hello', FakeAiProvider::$requests[0]['prompt']);
        $this->assertSame(3.0, FakeAiProvider::$requests[0]['timeout']);
    }

    public function test_no_verdict_counts_as_approved_and_says_what_went_wrong(): void
    {
        FakeAiProvider::answers(new ClientException('Unauthorized (401): sk-connector-secret', 401));
        $refused = $this->call('POST', '/client/moderation', ['text' => 'Hello', 'config' => $this->form()]);
        FakeAiProvider::answers(new NetworkException('cURL error 28: Operation timed out after 5000 ms'));
        $timedOut = $this->call('POST', '/client/moderation', ['text' => 'Hello', 'config' => $this->form()]);
        FakeAiProvider::answers('It looks fine to me.');
        $prose = $this->call('POST', '/client/moderation', ['text' => 'Hello', 'config' => $this->form()]);
        $badModel = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => ['configJson' => ['model' => 'not a model name']] + $this->form(),
        ]);

        $this->assertSame(
            [
                'success' => true,
                'isApproved' => true,
                'reason' => 'Error moderating with the provider.'
                    . ' (WordPress AI Client: the provider refused the request (HTTP 401).)',
            ],
            $this->body($refused)
        );
        $this->assertSame(
            'Error moderating with the provider.'
            . ' (WordPress AI Client: the provider did not answer (network error or timeout).)',
            $this->body($timedOut)['reason']
        );
        $this->assertSame(
            'Error moderating with the provider. (' . FakeAiProvider::NAME . ': the answer is not a verdict.)',
            $this->body($prose)['reason']
        );
        $this->assertSame(
            'Error moderating with the provider.'
            . ' (WordPress AI Client: the configured model is not a valid model name.)',
            $this->body($badModel)['reason']
        );
        foreach ([$refused, $timedOut, $prose, $badModel] as $response) {
            $this->assertArrayNotHasKey('unavailable', $this->body($response), 'The AI Client was there to ask.');
        }
        $this->assertCount(3, FakeAiProvider::$requests, 'With an unusable model name nothing is sent.');
    }

    /**
     * @return iterable<string, array{callable(): void, string, string}>
     */
    public static function sitesWhereNothingCanAnswer(): iterable
    {
        yield 'no AI provider is set up' => [
            static function (): void {
                FakeAiProvider::$configured = false;
            },
            AiClient::NO_PROVIDER,
            'No AI provider with text generation is set up in Settings > Connectors.',
        ];
        yield 'AI is turned off on the site' => [
            static function (): void {
                add_filter('wp_supports_ai', '__return_false');
            },
            AiClient::DISABLED,
            'AI is turned off on this site.',
        ];
        yield 'the site prevents the prompt' => [
            static function (): void {
                add_filter('wp_ai_client_prevent_prompt', '__return_true');
            },
            AiClient::PREVENTED,
            'The site prevented the request to the AI Client.',
        ];
    }

    /**
     * @dataProvider sitesWhereNothingCanAnswer
     *
     * @param callable(): void $arrange
     */
    public function test_where_nothing_can_answer_the_test_says_so(
        callable $arrange,
        string $state,
        string $reason
    ): void {
        $arrange();

        $response = $this->call('POST', '/client/moderation', ['text' => 'Hello', 'config' => $this->form()]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            ['success' => true, 'isApproved' => true, 'reason' => $reason, 'unavailable' => $state],
            $this->body($response)
        );
        $this->assertSame([], FakeAiProvider::$requests);
        $this->assertFalse(get_option(OptionNames::TOKEN_USAGE));
    }

    /**
     * The form's moderation settings, turned on.
     *
     * @return array<string, mixed>
     */
    private function form(): array
    {
        return [
            'enabled' => true,
            'prompt' => 'Is "{text}" acceptable?',
            'configJson' => ['timeout' => 5000],
            'failClosed' => false,
        ];
    }
}
