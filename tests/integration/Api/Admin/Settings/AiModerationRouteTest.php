<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\JsonOption;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;

/**
 * `GET /settings/ai-moderation`: whether WordPress's AI Client can answer the AI moderation, for the settings
 * screen, which has no provider or key of its own to show (WordPress.org review of 2026-12-27). The state is the
 * real AI Client's of the WordPress under test, with a provider that lives in the tests (FakeAiProvider); asking for
 * it sends nothing to a model. Only `manage_options` users are answered.
 */
final class AiModerationRouteTest extends AdminRoutesTestCase
{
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

    public function test_a_site_with_a_provider_is_ready(): void
    {
        FakeAiProvider::answers();
        $this->logIn('administrator');

        $response = $this->call('GET', '/settings/ai-moderation');

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            ['success' => true, 'state' => AiClient::READY, 'connectorsUrl' => admin_url('options-connectors.php')],
            $this->body($response)
        );
        $this->assertSame([], FakeAiProvider::$requests, 'Nothing is sent to a model.');
    }

    public function test_a_site_without_a_provider_is_sent_to_the_connectors_screen(): void
    {
        $this->logIn('administrator');

        $body = $this->body($this->call('GET', '/settings/ai-moderation'));

        $this->assertSame(AiClient::NO_PROVIDER, $body['state']);
        $this->assertSame(admin_url('options-connectors.php'), $body['connectorsUrl']);
    }

    public function test_the_state_says_what_else_keeps_the_ai_client_from_answering(): void
    {
        FakeAiProvider::answers();
        $this->logIn('administrator');

        add_filter('wp_ai_client_prevent_prompt', '__return_true');
        $prevented = $this->body($this->call('GET', '/settings/ai-moderation'));
        remove_filter('wp_ai_client_prevent_prompt', '__return_true');
        add_filter('wp_supports_ai', '__return_false');
        $disabled = $this->body($this->call('GET', '/settings/ai-moderation'));

        $this->assertSame(AiClient::PREVENTED, $prevented['state']);
        $this->assertSame(AiClient::DISABLED, $disabled['state']);
    }

    public function test_the_state_is_asked_with_the_saved_model_and_an_unusable_name_does_not_hide_it(): void
    {
        FakeAiProvider::answers();
        $this->logIn('administrator');
        $store = new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
        $store->save(['moderation' => ['enabled' => true, 'configJson' => ['model' => 'a-model-nobody-has']]]);

        $unknown = $this->body($this->call('GET', '/settings/ai-moderation'));
        // Written by hand: the settings screen refuses such a name.
        $option = new JsonOption(new WordPressOptionStore(), OptionNames::SETTINGS);
        $option->write(['moderation' => ['enabled' => true, 'configJson' => ['model' => 'not a model name']]]);
        $unusable = $this->body($this->call('GET', '/settings/ai-moderation'));

        $this->assertSame(AiClient::READY, $unknown['state'], 'The AI Client chooses among the site\'s models.');
        $this->assertSame(AiClient::READY, $unusable['state']);
    }

    public function test_only_users_who_manage_options_are_answered(): void
    {
        FakeAiProvider::answers();
        foreach (['editor', 'author', 'subscriber'] as $role) {
            $this->logIn($role);
            $this->assertSame(403, $this->call('GET', '/settings/ai-moderation')->get_status(), $role);
        }
        wp_set_current_user(0);
        $this->assertContains($this->call('GET', '/settings/ai-moderation')->get_status(), [401, 403]);
    }
}
