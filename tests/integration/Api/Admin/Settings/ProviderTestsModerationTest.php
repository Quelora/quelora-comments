<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use WP_Error;

/**
 * S4 `POST /client/moderation` (specs/admin-api.md S4) with the providers the plugin wires, on recorded answers
 * served by `pre_http_request`: the test answers the provider's verdict and reason, sends the stored key where the
 * form holds the mask and never returns it, says what went wrong when there is no verdict, and counts the tokens.
 */
final class ProviderTestsModerationTest extends AdminRoutesTestCase
{
    private const KEY = 'stored-gemini-key';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error */
    private array|WP_Error $answer = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => ['enabled' => false, 'provider' => 'Gemini', 'apiKey' => self::KEY],
        ]);
        $this->logIn('administrator');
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

    public function test_the_test_answers_the_providers_verdict_with_the_stored_key(): void
    {
        $this->answerWith('gemini-rejected.json');

        $response = $this->call('POST', '/client/moderation', [
            'cid' => 'local',
            'text' => 'Synthetic rude comment',
            'config' => $this->form('Gemini', Secret::MASK),
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            ['success' => true, 'isApproved' => false, 'reason' => 'The comment attacks another reader.'],
            $this->body($response)
        );
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent',
            $request['url']
        );
        $this->assertSame(self::KEY, $request['args']['headers']['x-goog-api-key']);
        $this->assertSame(
            'Is "Synthetic rude comment" acceptable?',
            json_decode((string) $request['args']['body'], true)['contents'][0]['parts'][0]['text']
        );
        $this->assertStringNotContainsString(self::KEY, (string) wp_json_encode($response->get_data()));
    }

    public function test_an_approval_answers_the_verdict_and_the_tokens_are_counted(): void
    {
        $this->answerWith('openai-approved.json');

        $response = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => $this->form('OpenAI', 'typed-openai-key'),
        ]);

        $this->assertSame(
            ['success' => true, 'isApproved' => true, 'reason' => 'Comment Approved'],
            $this->body($response)
        );
        $this->assertSame('Bearer typed-openai-key', $this->requests[0]['args']['headers']['Authorization']);
        $days = get_option(OptionNames::TOKEN_USAGE);
        $this->assertIsArray($days);
        $this->assertSame([["OpenAI\tgpt-6-luna\tmoderation" => [208, 12, 220, 1]]], array_values($days));
    }

    public function test_no_verdict_counts_as_approved_and_says_what_went_wrong(): void
    {
        $this->answerWith('openai-error-401.json', 401);
        $refused = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => $this->form('DeepSeek', 'typed-deepseek-key'),
        ]);
        $this->answer = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5000 ms');
        $timedOut = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => $this->form('Grok', 'typed-grok-key'),
        ]);
        $withoutKey = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => $this->form('OpenAI', ''),
        ]);

        $this->assertSame(
            [
                'success' => true,
                'isApproved' => true,
                'reason' => 'Error moderating with the provider. (DeepSeek: HTTP 401.)',
            ],
            $this->body($refused)
        );
        $this->assertSame(
            'Error moderating with the provider. (Grok: http_request_failed: cURL error 28: Operation timed out'
            . ' after 5000 ms)',
            $this->body($timedOut)['reason']
        );
        $this->assertSame(
            'Error moderating with the provider. (OpenAI: no API key is set.)',
            $this->body($withoutKey)['reason']
        );
        $this->assertCount(2, $this->requests, 'Without a key nothing is sent.');
        $this->assertSame('https://api.deepseek.com/chat/completions', $this->requests[0]['url']);
        $this->assertSame('https://api.x.ai/v1/chat/completions', $this->requests[1]['url']);
        $this->assertFalse(get_option(OptionNames::TOKEN_USAGE));
    }

    /**
     * The form's moderation settings, enabled, with a key (or the mask).
     *
     * @return array<string, mixed>
     */
    private function form(string $provider, string $key): array
    {
        return [
            'enabled' => true,
            'provider' => $provider,
            'apiKey' => $key,
            'prompt' => 'Is "{text}" acceptable?',
            'configJson' => ['timeout' => 5000],
            'failClosed' => false,
        ];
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
}
