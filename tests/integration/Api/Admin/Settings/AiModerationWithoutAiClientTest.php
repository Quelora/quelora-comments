<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Settings;

use Quelora\Comments\Domain\Moderation\Llm\AiClient;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WP_Error;

/**
 * The settings screen's AI moderation on a WordPress without the AI Client (before 7.0), which the plugin still
 * supports: the state says which WordPress it needs, with no connectors screen to send the administrator to, and
 * the test of the settings says the same and asks nobody. The plugin has no AI provider of its own to fall back on
 * (WordPress.org review of 2026-12-27).
 */
final class AiModerationWithoutAiClientTest extends AdminRoutesTestCase
{
    /** @var list<string> The addresses asked over HTTP: none is expected. */
    private array $http = [];

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'refuseHttp'], 10, 3);
        $this->logIn('administrator');
        if (FakeAiProvider::available()) {
            $this->markTestSkipped('This WordPress has the AI Client.');
        }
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

    public function test_the_state_says_which_wordpress_ai_moderation_needs(): void
    {
        $response = $this->call('GET', '/settings/ai-moderation');

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            ['success' => true, 'state' => AiClient::NEEDS_WORDPRESS, 'connectorsUrl' => ''],
            $this->body($response)
        );
    }

    public function test_the_test_of_the_settings_says_so_and_asks_nobody(): void
    {
        $response = $this->call('POST', '/client/moderation', [
            'text' => 'Hello',
            'config' => [
                'enabled' => true,
                'prompt' => 'Is "{text}" acceptable?',
                'configJson' => ['timeout' => 5000],
                'failClosed' => true,
            ],
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            [
                'success' => true,
                'isApproved' => true,
                'reason' => 'AI moderation needs WordPress 7.0 or later.',
                'unavailable' => AiClient::NEEDS_WORDPRESS,
            ],
            $this->body($response)
        );
        $this->assertSame([], $this->http);
        $this->assertFalse(get_option(OptionNames::TOKEN_USAGE));
    }
}
