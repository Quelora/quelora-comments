<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Api\Admin\Settings\ProviderTestsController;
use Quelora\Comments\Domain\Moderation\Llm\ModerationAnalysis;
use Quelora\Comments\Domain\Moderation\Toxicity\ToxicityAnalysis;
use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Unit\Doubles\RecordingLlmProvider;
use Quelora\Comments\Tests\Unit\Doubles\RecordingToxicityProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The provider tests (S4, S5) answer the provider's verdict. The toxicity test sends the stored secret where the
 * form sends the mask (decision D46), the form's own value otherwise; the moderation test has no secret to send: the
 * model is asked through WordPress's AI Client, which holds the provider's credentials.
 */
final class ProviderTestsSecretsTest extends WP_UnitTestCase
{
    private RecordingLlmProvider $llm;

    private RecordingToxicityProvider $toxicity;

    private ProviderTestsController $controller;

    public function set_up(): void
    {
        parent::set_up();
        $store = new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
        $store->save([
            'moderation' => ['enabled' => false, 'prompt' => 'Saved: {text}'],
            'toxicity' => ['providerDetails' => ['Perspective' => ['apiKey' => 'stored-perspective-key']]],
        ]);
        $this->llm = new RecordingLlmProvider('Comment Rejected');
        $this->toxicity = new RecordingToxicityProvider(['toxicity' => 0.9, 'insult' => 0.1]);
        $this->controller = new ProviderTestsController(
            $store,
            new ModerationAnalysis($this->llm),
            new ToxicityAnalysis(['perspective' => $this->toxicity])
        );
    }

    public function test_the_moderation_test_sends_the_forms_settings_and_no_key(): void
    {
        $config = ['enabled' => true, 'provider' => 'OpenAI', 'apiKey' => Secret::MASK, 'prompt' => 'Is "{text}" ok?'];

        $masked = $this->handle('/client/moderation', ['cid' => 'local', 'text' => 'Hi', 'config' => $config]);
        $typed = $this->handle('/client/moderation', ['text' => 'Hi', 'config' => ['apiKey' => 'typed-key'] + $config]);

        $this->assertSame(
            ['success' => true, 'isApproved' => false, 'reason' => 'Comment Rejected'],
            $masked->get_data()
        );
        $this->assertSame(200, $typed->get_status());
        $this->assertSame([[[], 'Is "Hi" ok?'], [[], 'Is "Hi" ok?']], $this->llm->calls);
        $this->assertStringNotContainsString('typed-key', (string) wp_json_encode($this->llm->calls));
    }

    public function test_the_toxicity_test_uses_the_stored_key_for_the_mask(): void
    {
        $config = [
            'enabled' => true,
            'provider' => 'Perspective',
            'thresholds' => ['toxicity' => 0.95],
            'providerDetails' => ['Perspective' => ['apiKey' => Secret::MASK, 'url' => '']],
        ];

        $response = $this->handle(
            '/client/local/test-toxicity',
            ['text' => 'Hallo', 'language' => 'de', 'toxicityConfig' => $config],
            ['cid' => 'local']
        );

        $this->assertSame(
            ['success' => true, 'isPolite' => true, 'scores' => ['toxicity' => 0.9, 'insult' => 0.1]],
            json_decode((string) wp_json_encode($response->get_data()), true)
        );
        $this->assertSame(
            [['Hallo', 'de', ['apiKey' => 'stored-perspective-key', 'url' => '']]],
            $this->toxicity->calls
        );
    }

    /**
     * Calls a route's handler directly, as the registrar does after the checks.
     *
     * @param array<string, mixed>  $body
     * @param array<string, string> $urlParams
     */
    private function handle(string $path, array $body, array $urlParams = []): WP_REST_Response
    {
        foreach ($this->controller->routes() as $route) {
            $pattern = '#^' . $route->path . '$#';
            if (1 === preg_match($pattern, $path)) {
                $request = new WP_REST_Request($route->method, '/quelora/v1/admin' . $path);
                $request->set_header('Content-Type', 'application/json');
                $request->set_body((string) wp_json_encode($body));
                $request->set_url_params($urlParams);

                return ($route->handler)($request);
            }
        }
        $this->fail('No route for ' . $path);
    }
}
