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
    private const KEY = 'stored-detoxifi-key';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error */
    private array|WP_Error $answer = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'toxicity' => ['providerDetails' => ['Detoxifi' => ['apiKey' => self::KEY, 'url' => '']]],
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
        $this->answerWith('detoxifi-toxic.json');

        $response = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Synthetic toxic text',
            'language' => 'en',
            'toxicityConfig' => $this->detoxifi(Secret::MASK),
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            [
                'success' => true,
                'isPolite' => false,
                'scores' => [
                    'toxicity' => 0.974512,
                    'severe_toxicity' => 0.112954,
                    'obscene' => 0.583201,
                    'threat' => 0.006127,
                    'insult' => 0.861344,
                    'identity_attack' => 0.009821,
                ],
            ],
            $this->body($response)
        );
        $this->assertCount(1, $this->requests);
        $this->assertSame('Bearer ' . self::KEY, $this->requests[0]['args']['headers']['Authorization']);
        $this->assertStringNotContainsString(self::KEY, $this->requests[0]['url']);
        $this->assertSame('en', json_decode((string) $this->requests[0]['args']['body'], true)['language']);
        $this->assertStringNotContainsString(self::KEY, (string) wp_json_encode($response->get_data()));
    }

    public function test_the_forms_thresholds_decide(): void
    {
        $this->answerWith('detoxifi-toxic.json');
        $config = ['thresholds' => ['toxicity' => 0.99, 'insult' => 0.99]] + $this->detoxifi('typed-key');

        $response = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $config]);

        $this->assertTrue($this->body($response)['isPolite']);
        $this->assertSame('Bearer typed-key', $this->requests[0]['args']['headers']['Authorization']);
        // The original's default language when the form sends none.
        $this->assertSame('es', json_decode((string) $this->requests[0]['args']['body'], true)['language']);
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
            'toxicityConfig' => $this->detoxifi(Secret::MASK),
        ]);
        $this->answerWith('detoxifi-error-503.json', 503);
        $refused = $this->call('POST', '/client/local/test-toxicity', [
            'text' => 'Text',
            'toxicityConfig' => $this->detoxifi(Secret::MASK),
        ]);

        foreach ([$timedOut, $refused] as $response) {
            $this->assertSame(200, $response->get_status());
            $this->assertSame(['success' => true, 'isPolite' => null, 'scores' => null], $this->body($response));
        }
        $this->assertCount(2, $this->requests);
    }

    public function test_the_stored_key_is_not_tested_with_a_new_url(): void
    {
        // Finding S-12: the mask stands for the stored key only with the URL it was saved with.
        $this->answerWith('detoxifi-polite.json');
        $moved = $this->detoxifi(Secret::MASK);
        $moved['providerDetails']['Detoxifi']['url'] = 'https://elsewhere.example.test/analyze';
        $typed = $this->detoxifi('typed-key');
        $typed['providerDetails']['Detoxifi']['url'] = 'https://elsewhere.example.test/analyze';

        $refused = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $moved]);
        $this->assertSame(
            [400, ['success' => false, 'error' => 'Enter the API key again to use it with a new URL.']],
            [$refused->get_status(), $this->body($refused)]
        );
        $this->assertSame([], $this->requests);

        $accepted = $this->call('POST', '/client/local/test-toxicity', ['text' => 'Text', 'toxicityConfig' => $typed]);
        $this->assertSame(200, $accepted->get_status());
        $this->assertSame('https://elsewhere.example.test/analyze', $this->requests[0]['url']);
        $this->assertSame('Bearer typed-key', $this->requests[0]['args']['headers']['Authorization']);
    }

    /**
     * The form's Detoxifi configuration with a key (or the mask).
     *
     * @return array<string, mixed>
     */
    private function detoxifi(string $key): array
    {
        return [
            'enabled' => true,
            'provider' => 'Detoxifi',
            'thresholds' => array_fill_keys(
                ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'],
                0.8
            ),
            'providerDetails' => [
                'Detoxifi' => ['apiKey' => $key, 'url' => ''],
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
