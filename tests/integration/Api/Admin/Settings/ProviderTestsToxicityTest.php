<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use WP_Error;

/**
 * S5 `POST /client/:cid/test-toxicity` (specs/admin-api.md S5) with the providers the plugin wires, on recorded
 * answers served by `pre_http_request`: the test answers the provider's scores and verdict, sends the stored key
 * where the form holds the mask and never returns it, and reports a provider failure as no scores (step 7).
 */
final class ProviderTestsToxicityTest extends AdminRoutesTestCase
{
    private const KEY = 'stored-perspective-key';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error */
    private array|WP_Error $answer = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'toxicity' => ['providerDetails' => ['Perspective' => ['apiKey' => self::KEY, 'url' => '']]],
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

    public function test_the_test_answers_the_providers_scores_with_the_stored_key(): void
    {
        $this->answerWith('perspective-toxic.json');

        $response = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Synthetic toxic text',
            'language' => 'en',
            'toxicityConfig' => $this->perspective(Secret::MASK),
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            [
                'success' => true,
                'isPolite' => false,
                'scores' => [
                    'toxicity' => 0.9208099,
                    'severe_toxicity' => 0.33762714,
                    'obscene' => 0.12452364,
                    'threat' => 0.051617846,
                    'insult' => 0.88116777,
                    'identity_attack' => 0.07152426,
                ],
            ],
            $this->body($response)
        );
        $this->assertCount(1, $this->requests);
        $this->assertSame(self::KEY, $this->requests[0]['args']['headers']['x-goog-api-key']);
        $this->assertStringNotContainsString(self::KEY, $this->requests[0]['url']);
        $this->assertSame(['en'], json_decode((string) $this->requests[0]['args']['body'], true)['languages']);
        $this->assertStringNotContainsString(self::KEY, (string) wp_json_encode($response->get_data()));
    }

    public function test_the_forms_thresholds_decide(): void
    {
        $this->answerWith('perspective-toxic.json');
        $config = ['thresholds' => ['toxicity' => 0.95, 'insult' => 0.95]] + $this->perspective('typed-key');

        $response = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $config]);

        $this->assertTrue($this->body($response)['isPolite']);
        $this->assertSame('typed-key', $this->requests[0]['args']['headers']['x-goog-api-key']);
        // The original's default language when the form sends none.
        $this->assertSame(['es'], json_decode((string) $this->requests[0]['args']['body'], true)['languages']);
    }

    public function test_detoxifi_answers_through_its_url(): void
    {
        $this->answerWith('detoxifi-polite.json');
        $config = [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'providerDetails' => ['Detoxifi' => ['apiKey' => '', 'url' => 'http://detoxify.internal.test/moderate']],
        ];

        $response = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Texto amable',
            'toxicityConfig' => $config,
        ]);

        $this->assertTrue($this->body($response)['isPolite']);
        $this->assertSame(0.000734, $this->body($response)['scores']['toxicity']);
        $this->assertSame('http://detoxify.internal.test/moderate', $this->requests[0]['url']);
        $this->assertArrayNotHasKey('Authorization', $this->requests[0]['args']['headers']);
    }

    public function test_a_provider_failure_answers_no_scores(): void
    {
        $this->answer = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5000 ms');

        $timedOut = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Text',
            'toxicityConfig' => $this->perspective(Secret::MASK),
        ]);
        $this->answerWith('perspective-error-400.json', 400);
        $refused = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Text',
            'toxicityConfig' => $this->perspective(Secret::MASK),
        ]);
        $withoutKey = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Text',
            'toxicityConfig' => $this->perspective(''),
        ]);

        foreach ([$timedOut, $refused, $withoutKey] as $response) {
            $this->assertSame(200, $response->get_status());
            $this->assertSame(['success' => true, 'isPolite' => null, 'scores' => null], $this->body($response));
        }
        $this->assertCount(2, $this->requests, 'Without a key nothing is sent.');
    }

    public function test_the_stored_key_is_not_tested_with_a_new_url(): void
    {
        // Finding S-12: the mask stands for the stored key only with the URL it was saved with.
        $this->answerWith('perspective-polite.json');
        $moved = $this->perspective(Secret::MASK);
        $moved['providerDetails']['Perspective']['url'] = 'https://elsewhere.example.test/analyze';
        $typed = $this->perspective('typed-key');
        $typed['providerDetails']['Perspective']['url'] = 'https://elsewhere.example.test/analyze';

        $refused = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $moved]);
        $this->assertSame(
            [400, ['success' => false, 'error' => 'Enter the API key again to use it with a new URL.']],
            [$refused->get_status(), $this->body($refused)]
        );
        $this->assertSame([], $this->requests);

        $accepted = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $typed]);
        $this->assertSame(200, $accepted->get_status());
        $this->assertSame('https://elsewhere.example.test/analyze', $this->requests[0]['url']);
        $this->assertSame('typed-key', $this->requests[0]['args']['headers']['x-goog-api-key']);
    }

    /**
     * The form's Perspective configuration with a key (or the mask).
     *
     * @return array<string, mixed>
     */
    private function perspective(string $key): array
    {
        return [
            'enabled' => true,
            'provider' => 'Perspective',
            'thresholds' => array_fill_keys(
                ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'],
                0.8
            ),
            'providerDetails' => [
                'Perspective' => ['apiKey' => $key, 'url' => ''],
                'Detoxifi' => ['apiKey' => '', 'url' => ''],
            ],
        ];
    }

    /**
     * Answers every provider request with a recorded body.
     */
    private function answerWith(string $fixture, int $status = 200): void
    {
        $this->answer = [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/toxicity/' . $fixture),
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }
}
