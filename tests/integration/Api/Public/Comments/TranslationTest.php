<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;
use WP_REST_Response;

/**
 * `GET /comments/{entity}/comment/{comment}/translate` with a provider (specs/public-api.md §5.7, decision D83),
 * Google Cloud Translation's recorded answers (tests/fixtures/translation/) served by `pre_http_request`: nothing
 * reaches the network. A translation is stored per comment and language and served again without asking Google; an
 * edit or a delete clears it; a provider failure stores nothing and is logged without the key or the text; the
 * widget is offered the Translate link only while translation is set up.
 */
final class TranslationTest extends CommentsTestCase
{
    private const KEY = 'synthetic-google-key-0001';

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error The answer every provider request gets. */
    private array|WP_Error $answer = [];

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerProvider'], 10, 3);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-translation-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->answerWith('google-translate.json');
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

    public function test_without_a_provider_translation_is_not_available(): void
    {
        foreach ([[], ['enabled' => false], ['provider' => 'DeepL'], ['apiKey' => '']] as $module) {
            if ([] !== $module) {
                $this->saveGoogle($module);
            }

            $response = $this->translate('COMMENT_ID');

            $this->assertSame(503, $response->get_status());
            $this->assertSame(['message' => 'Translation is not available.'], $this->body($response));
        }
        $this->assertSame([], $this->requests);
    }

    public function test_a_comment_is_translated_into_the_readers_language(): void
    {
        $this->saveGoogle();

        $response = $this->translate('COMMENT_ID');

        $this->assertSame(200, $response->get_status());
        $this->assertSame(['translation' => 'Un comentario sintético sobre el artículo.'], $this->body($response));
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('https://translation.googleapis.com/language/translate/v2', $request['url']);
        $this->assertStringNotContainsString(self::KEY, $request['url'], 'The key never travels in the URL.');
        $this->assertSame('POST', $request['args']['method']);
        $this->assertSame(self::KEY, $request['args']['headers']['X-Goog-Api-Key']);
        $this->assertEquals(5.0, $request['args']['timeout']);
        // User 1's widget shows Spanish (`settings.interface.defaultLanguage`, the column's default).
        $this->assertSame(
            ['q' => 'Contract fixture comment (edited)', 'target' => 'es', 'format' => 'text'],
            json_decode((string) $request['args']['body'], true)
        );
        $this->assertSame(
            [['language' => 'es', 'text' => 'Un comentario sintético sobre el artículo.', 'position' => '0']],
            $this->translations('COMMENT_ID')
        );
    }

    public function test_a_stored_translation_is_served_without_asking_the_provider(): void
    {
        $this->saveGoogle();
        $this->translate('COMMENT_ID');
        $this->answer = new WP_Error('http_request_failed', 'Google must not be asked again.');

        $again = $this->translate('COMMENT_ID', $this->user2['token']);

        $this->assertSame(200, $again->get_status());
        $this->assertSame(['translation' => 'Un comentario sintético sobre el artículo.'], $this->body($again));
        $this->assertCount(1, $this->requests);
    }

    public function test_each_language_is_translated_and_stored_once(): void
    {
        $this->saveGoogle();
        $this->translate('COMMENT_ID');
        $this->setInterfaceLanguage($this->user2['profile']->id, 'fr');
        $this->answerWith('google-translate-entities.json');

        $french = $this->translate('COMMENT_ID', $this->user2['token']);

        $this->assertSame(200, $french->get_status());
        $this->assertSame(
            ['translation' => '"Tom & Jerry" no es HTML, l\'arte &lt; nada'],
            $this->body($french),
            'Entities are decoded once, and what looks like a tag is not kept.'
        );
        $this->assertCount(2, $this->requests);
        $this->assertSame('fr', json_decode((string) $this->requests[1]['args']['body'], true)['target']);
        $this->assertSame(['es', 'fr'], array_column($this->translations('COMMENT_ID'), 'language'));
        $this->assertSame(['0', '1'], array_column($this->translations('COMMENT_ID'), 'position'));
    }

    public function test_a_language_the_widget_does_not_offer_is_not_a_target(): void
    {
        $this->saveGoogle();
        // The setting accepts any text through the API; the widget offers only its own languages.
        $this->setInterfaceLanguage($this->user1['profile']->id, 'xq');

        $this->translate('COMMENT_ID');

        $this->assertCount(1, $this->requests);
        $target = json_decode((string) $this->requests[0]['args']['body'], true)['target'];
        $this->assertContains($target, InterfaceLanguage::SHIPPED);
    }

    public function test_a_translation_is_plain_text(): void
    {
        $this->saveGoogle();
        $this->answerWith('google-translate-markup.json');

        $response = $this->translate('COMMENT_ID');

        $this->assertSame(['translation' => 'Texto traducido en negrita'], $this->body($response));
    }

    public function test_an_edit_clears_the_translations(): void
    {
        $this->saveGoogle();
        $this->fresh('COMMENT_ID');
        $this->translate('COMMENT_ID');
        $this->assertCount(1, $this->translations('COMMENT_ID'));

        $this->assertSame(200, $this->send('comments/edit')->status);

        $this->assertSame([], $this->translations('COMMENT_ID'));
        $this->translate('COMMENT_ID');
        $this->assertCount(2, $this->requests, 'The edited text is translated again.');
    }

    public function test_a_refused_edit_keeps_the_translations(): void
    {
        $this->saveGoogle();
        $this->translate('COMMENT_ID');

        // COMMENT_ID is 50 minutes old: past the edit window.
        $this->assertSame(403, $this->send('comments/edit')->status);

        $this->assertCount(1, $this->translations('COMMENT_ID'));
    }

    public function test_a_delete_clears_the_translations_and_hides_the_text(): void
    {
        $this->saveGoogle();
        $this->undeleted();
        $this->translate('DELETE_ID');
        $this->assertCount(1, $this->translations('DELETE_ID'));

        $this->assertSame(200, $this->send('comments/delete')->status);

        $this->assertSame([], $this->translations('DELETE_ID'));
        $response = $this->translate('DELETE_ID');
        $this->assertSame(404, $response->get_status());
        $this->assertSame(['message' => 'Comment not found.'], $this->body($response));
        $this->assertCount(1, $this->requests);
    }

    public function test_a_comment_of_a_post_that_is_not_public_is_not_translated(): void
    {
        $this->saveGoogle();
        foreach ([['post_status' => 'draft'], ['post_status' => 'publish', 'post_password' => 'synthetic']] as $post) {
            wp_update_post(['ID' => (int) $this->post->wpPostId] + $post);

            $response = $this->translate('COMMENT_ID');

            $this->assertSame(404, $response->get_status(), (string) wp_json_encode($post));
            $this->assertSame(['message' => 'Comment not found.'], $this->body($response));
        }
        $this->assertSame([], $this->requests, 'The provider is not asked.');
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function providerFailures(): iterable
    {
        yield 'timeout' => [null, 0];
        yield 'invalid key' => ['google-error-400.json', 400];
        yield 'API disabled' => ['google-error-403.json', 403];
        yield 'malformed answer' => ['google-translate-empty.json', 200];
    }

    public function test_without_a_persistent_cache_a_translation_loop_is_refused_at_the_strict_limit(): void
    {
        // Decision D88: a failed translation stores nothing and asks the provider again, so every translation
        // request is counted in the rate events table.
        $this->assertNoPersistentCache();
        $this->saveGoogle();
        $this->answer = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        for ($i = 1; $i <= 10; ++$i) {
            $this->assertSame(500, $this->translate('COMMENT_ID')->get_status(), 'Request ' . $i);
        }

        $response = $this->translate('COMMENT_ID');

        $this->assertSame(429, $response->get_status());
        $this->assertSame('Too many requests. Please slow down. [Strict]', $response->get_data());
        $this->assertCount(10, $this->requests);
        $this->assertSame(
            500,
            $this->translate('COMMENT_ID', $this->user2['token'])->get_status(),
            'Another member has counters of their own.'
        );
    }

    /**
     * @dataProvider providerFailures
     */
    public function test_a_provider_failure_stores_nothing_and_is_logged(?string $fixture, int $status): void
    {
        $this->saveGoogle();
        if (null === $fixture) {
            $this->answer = new WP_Error(
                'http_request_failed',
                'cURL error 28: Operation timed out after 5000 milliseconds with 0 bytes received'
            );
        } else {
            $this->answerWith($fixture, $status);
        }

        $response = $this->translate('COMMENT_ID');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['error' => ['message' => 'Translation failed.', 'status' => 500]], $this->body($response));
        $this->assertSame([], $this->translations('COMMENT_ID'));
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('Quelora Comments: translation failed. Google Translate: ', $log);
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('Contract fixture comment', $log);
    }

    public function test_the_widget_offers_translation_only_while_it_is_set_up(): void
    {
        $this->configurePost('{"language":{"auto_translate":true}}');
        $this->assertFalse($this->autoTranslate(), 'Without a provider the link would lead to a 503.');

        $this->saveGoogle();
        $this->assertTrue($this->autoTranslate());

        $this->configurePost('{}');
        $this->assertFalse($this->autoTranslate(), 'The post does not ask for it.');
    }

    /**
     * `language.auto_translate` of the scenario's post in `GET /posts/stats`.
     */
    private function autoTranslate(): bool
    {
        $response = $this->dispatch('GET', '/posts/stats?entities=' . rawurlencode('["' . $this->post->entity . '"]'));
        $this->assertSame(200, $response->get_status());

        return $this->body($response)['posts'][0]['config']['language']['auto_translate'];
    }

    /**
     * Asks for a scenario comment's translation as a user (user 1 by default).
     */
    private function translate(string $name, ?string $token = null): WP_REST_Response
    {
        return $this->dispatch(
            'GET',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars[$name] . '/translate',
            ['Authorization' => 'Bearer ' . ($token ?? $this->user1['token'])]
        );
    }

    /**
     * The stored translations of a scenario comment, in order.
     *
     * @return list<array{language: string, text: string, position: string}>
     */
    private function translations(string $name): array
    {
        /** @var list<array{language: string, text: string, position: string}> $rows */
        $rows = $this->db()->get_results(
            $this->db()->prepare(
                'SELECT language, text, position FROM %i WHERE comment_id = %s ORDER BY position',
                $this->table(TableRegistry::COMMENT_TRANSLATES),
                $this->vars[$name]
            ),
            ARRAY_A
        );

        return $rows;
    }

    /**
     * Sets the language a profile's widget shows.
     */
    private function setInterfaceLanguage(string $profileId, string $language): void
    {
        $this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['settings_interface_defaultLanguage' => $language],
            ['_id' => $profileId]
        );
    }

    /**
     * Saves the site's `translation` module with Google and its key, as the settings screen does.
     *
     * @param array<string, mixed> $module Values over the set-up module.
     */
    private function saveGoogle(array $module = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'translation' => $module + ['enabled' => true, 'provider' => 'Google Translate', 'apiKey' => self::KEY],
        ]);
    }

    /**
     * Answers every provider request with a recorded body.
     */
    private function answerWith(string $fixture, int $status = 200): void
    {
        $this->answer = [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/translation/' . $fixture),
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }
}
