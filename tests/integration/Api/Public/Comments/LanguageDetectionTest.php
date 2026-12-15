<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;
use WP_REST_Response;

/**
 * Language detection of new comments, replies and edits (specs/services.md §7, step 9, decision D83) through the
 * public API, the Detect Language API's recorded answers (tests/fixtures/translation/) served by `pre_http_request`.
 * A post with `language.auto_translate` and a provider set up stores the detected language; any other post stores
 * the site's (decision D13); a failure stores `un` and accepts the comment (fail open).
 */
final class LanguageDetectionTest extends CommentsTestCase
{
    private const KEY = 'synthetic-detectlanguage-key-0001';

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
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-language-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->answerWith('detectlanguage.json');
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

    public function test_a_post_that_asks_for_it_stores_the_detected_language(): void
    {
        $this->saveDetection();
        $this->configurePost('{"language":{"auto_translate":true}}');

        $response = $this->create('Un texte synthétique');

        $this->assertSame(201, $response->get_status());
        $this->assertSame('fr', $this->body($response)['comment']['language']);
        $this->assertSame('fr', $this->rowById($this->body($response)['comment']['_id'])['language']);
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('https://ws.detectlanguage.com/v3/detect', $request['url']);
        $this->assertSame('Bearer ' . self::KEY, $request['args']['headers']['Authorization']);
        $this->assertEquals(3.0, $request['args']['timeout']);
        $this->assertSame(['q' => 'Un texte synthétique'], json_decode((string) $request['args']['body'], true));
    }

    public function test_the_site_default_asks_for_it_too(): void
    {
        $this->saveDetection();
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['language' => ['auto_translate' => true]]);

        $response = $this->create('Un texte synthétique');

        $this->assertSame('fr', $this->body($response)['comment']['language']);
    }

    public function test_replies_and_edits_are_detected_too(): void
    {
        $this->saveDetection();
        $this->configurePost('{"language":{"auto_translate":true}}');
        $this->fresh('COMMENT_ID');

        $reply = $this->send('comments/reply');
        $edit = $this->send('comments/edit');

        $this->assertSame(201, $reply->status);
        $this->assertSame('fr', $this->rowById((string) $reply->body->comment->_id)['language']);
        $this->assertSame(200, $edit->status);
        $this->assertSame('fr', $this->rowById($this->vars['COMMENT_ID'])['language']);
        $this->assertCount(2, $this->requests);
    }

    public function test_without_auto_translate_the_comment_has_the_sites_language(): void
    {
        $this->saveDetection();

        $response = $this->create('Un texte synthétique');

        $this->assertSame('es', $this->body($response)['comment']['language']);
        $this->assertSame([], $this->requests);
    }

    public function test_without_a_provider_the_comment_has_the_sites_language(): void
    {
        $this->configurePost('{"language":{"auto_translate":true}}');
        foreach ([[], ['enabled' => false], ['provider' => ''], ['apiKey' => '']] as $module) {
            if ([] !== $module) {
                $this->saveDetection($module);
            }

            $response = $this->create('Un texte synthétique');

            $this->assertSame('es', $this->body($response)['comment']['language']);
        }
        $this->assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function providerFailures(): iterable
    {
        yield 'timeout' => [null, 0];
        yield 'invalid key' => ['detectlanguage-error-401.json', 401];
        yield 'malformed answer' => ['proxy-error.html', 200];
    }

    /**
     * @dataProvider providerFailures
     */
    public function test_a_provider_failure_labels_the_comment_unknown(?string $fixture, int $status): void
    {
        $this->saveDetection();
        $this->configurePost('{"language":{"auto_translate":true}}');
        if (null === $fixture) {
            $this->answer = new WP_Error(
                'http_request_failed',
                'cURL error 28: Operation timed out after 3000 milliseconds with 0 bytes received'
            );
        } else {
            $this->answerWith($fixture, $status);
        }

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $this->assertSame('un', $this->body($response)['comment']['language']);
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString(
            'Quelora Comments: language detection failed, comment labeled "un". Detect Language API: ',
            $log
        );
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('Private words', $log);
    }

    public function test_a_refused_comment_is_not_detected(): void
    {
        $this->saveDetection();
        $this->configurePost('{"language":{"auto_translate":true},"moderation":{"banned_words":["forbidden"]}}');

        $response = $this->create('A forbidden text');

        $this->assertSame(500, $response->get_status());
        $this->assertSame([], $this->requests);
    }

    /**
     * Saves the site's `language` module with the Detect Language API and its key.
     *
     * @param array<string, mixed> $module Values over the set-up module.
     */
    private function saveDetection(array $module = []): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'language' => $module + ['enabled' => true, 'provider' => 'Detect Language API', 'apiKey' => self::KEY],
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

    /**
     * Creates a comment as user 1 on the scenario's post.
     */
    private function create(string $text): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => $text]
        );
    }
}
