<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WP_Error;

/**
 * AI moderation of a new comment on a WordPress without the AI Client (before 7.0), which the plugin still
 * supports: nothing can answer, so the comment passes unchecked as on a site with no provider set up. It is not a
 * failure: `failClosed` does not apply, nothing is logged and no address is asked, since the plugin has no AI
 * provider of its own (WordPress.org review of 2026-12-27).
 */
final class LlmModerationWithoutAiClientTest extends CommentsTestCase
{
    /** @var list<string> The addresses the plugin asked over HTTP: none is expected. */
    private array $http = [];

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'refuseHttp'], 10, 3);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-llm-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        if (FakeAiProvider::available()) {
            $this->markTestSkipped('This WordPress has the AI Client.');
        }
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

    public function test_the_comment_passes_unchecked_even_failing_closed(): void
    {
        $this->configurePost('{"moderation":{"enable_content_moderation":true,"moderation_prompt":""}}');
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => [
                'enabled' => true,
                'prompt' => 'Review "{text}" and answer Comment Approved or Comment Rejected.',
                'configJson' => ['max_tokens' => 1000, 'timeout' => 5000],
                'failClosed' => true,
            ],
        ]);
        $posts = $this->postComments();

        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => 'Private words of an author']
        );

        $this->assertSame(201, $response->get_status());
        $this->assertSame($posts + 1, $this->postComments());
        $this->assertSame([], $this->http);
        $this->assertSame('', (string) file_get_contents($this->log), 'Not a failure: nothing is logged.');
        $this->assertFalse(get_option(OptionNames::TOKEN_USAGE));
    }
}
