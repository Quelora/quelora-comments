<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Moderation\Akismet\AkismetSpamFilter;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Integrations\AiClient\FakeAiProvider;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WP_Error;
use WP_REST_Response;

/**
 * Akismet's check of new comments and replies through the public API, with the Akismet stand-in of
 * tests/integration/akismet.php in Akismet's test mode. Akismet's answers are served by `pre_http_request` as
 * Akismet's test mode gives them: the author `akismet-guaranteed-spam` is spam, anyone else is not. Nothing reaches
 * the network.
 *
 * Spam is refused with the original 500 and the content rejection message; Akismet without a key asks nothing;
 * without a verdict the comment is accepted and the failure logged; edits are not checked; the local checks run
 * before Akismet and the language model after it.
 */
final class AkismetTest extends CommentsTestCase
{
    private const KEY = 'test-akismet-key';

    private const SPAM_AUTHOR = 'akismet-guaranteed-spam';

    private const BLOCKED = ['message' => 'Your comment has been blocked due to inappropriate content.'];

    /** @var list<array{url: string, args: array<string, mixed>}> */
    private array $requests = [];

    /** @var array<string, mixed>|WP_Error|null A failure every Akismet request gets; null to answer as Akismet. */
    private array|WP_Error|null $failure = null;

    private string $log = '';

    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        add_filter('pre_http_request', [$this, 'answerAkismet'], 10, 3);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-akismet-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        update_option('wordpress_api_key', self::KEY);
    }

    public function tear_down(): void
    {
        FakeAiProvider::reset();
        ini_set('error_log', $this->previousLog);
        if (is_file($this->log)) {
            unlink($this->log);
        }
        parent::tear_down();
    }

    /**
     * The `pre_http_request` filter: records every request and answers Akismet's as its test mode does. A request to
     * another host fails as a transport error.
     *
     * @param false|array<string, mixed>|WP_Error $preempt
     * @param array<string, mixed>                $args
     * @return false|array<string, mixed>|WP_Error
     */
    public function answerAkismet(mixed $preempt, array $args, string $url): mixed
    {
        $this->requests[] = ['url' => $url, 'args' => $args];
        if ('rest.akismet.com' !== wp_parse_url($url, PHP_URL_HOST)) {
            return new WP_Error('http_request_failed', 'Only Akismet answers in this test.');
        }
        if (null !== $this->failure) {
            return $this->failure;
        }
        $spam = self::SPAM_AUTHOR === ($this->parameters(count($this->requests) - 1)['comment_author'] ?? null);

        return self::answer(200, $spam ? 'true' : 'false', $spam ? ['x-akismet-pro-tip' => 'discard'] : []);
    }

    public function test_a_comment_akismet_calls_spam_is_refused(): void
    {
        $this->nameProfile(self::SPAM_AUTHOR);
        $posts = $this->postComments();

        $response = $this->create('Buy cheap watches now');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::BLOCKED, $this->body($response));
        $this->assertSame($posts, $this->postComments());
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://rest.akismet.com/1.1/comment-check', $this->requests[0]['url']);
        $this->assertNotNull($this->post->link);
        $this->assertSame(
            [
                'blog' => (string) get_option('home'),
                'user_ip' => self::IP,
                'user_agent' => 'Synthetic Browser/1.0',
                'referrer' => 'https://example.test/a-post/',
                'permalink' => $this->post->link,
                'comment_type' => 'comment',
                'comment_author' => self::SPAM_AUTHOR,
                'comment_content' => 'Buy cheap watches now',
                'blog_lang' => 'es_ES',
                'blog_charset' => 'UTF-8',
                'is_test' => 'true',
                'api_key' => self::KEY,
            ],
            $this->parameters(0)
        );
        $this->assertSame('', (string) file_get_contents($this->log));
    }

    public function test_a_comment_akismet_accepts_is_stored(): void
    {
        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status());
        $this->assertCount(1, $this->requests);
        $this->assertSame('Fixture User', $this->parameters(0)['comment_author']);
    }

    public function test_a_reply_is_checked_as_a_reply(): void
    {
        $this->nameProfile(self::SPAM_AUTHOR);

        $response = $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            ['Authorization' => 'Bearer ' . $this->user1['token']],
            ['text' => 'Buy cheap watches now']
        );

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::BLOCKED, $this->body($response));
        $this->assertSame('reply', $this->parameters(0)['comment_type']);
    }

    public function test_a_first_comment_names_its_author_from_the_wordpress_account(): void
    {
        $userId = self::factory()->user->create(['first_name' => self::SPAM_AUTHOR]);
        $token = $this->mint($userId);
        wp_set_current_user(0);

        $response = $this->create('Buy cheap watches now', $token);

        $this->assertSame(500, $response->get_status());
        $this->assertSame(self::SPAM_AUTHOR, $this->parameters(0)['comment_author']);
        $this->assertSame(0, (int) $this->db()->get_var($this->db()->prepare(
            'SELECT COUNT(*) FROM %i WHERE wp_user_id = %d',
            $this->table(TableRegistry::PROFILES),
            $userId
        )), 'A refused first comment creates no profile.');
    }

    /**
     * @return iterable<string, array{array<string, mixed>|WP_Error, string}>
     */
    public static function noVerdicts(): iterable
    {
        yield 'timeout' => [
            new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 15000 milliseconds'),
            'No answer from Akismet.',
        ];
        yield 'server error' => [self::answer(500, ''), 'No answer from Akismet.'];
        yield 'rejected key' => [
            self::answer(200, 'invalid', ['x-akismet-debug-help' => 'We were unable to verify your API key.']),
            'Unexpected answer from Akismet: We were unable to verify your API key.',
        ];
    }

    /**
     * @dataProvider noVerdicts
     * @param array<string, mixed>|WP_Error $failure
     */
    public function test_without_a_verdict_the_comment_is_accepted(array|WP_Error $failure, string $logged): void
    {
        $this->nameProfile(self::SPAM_AUTHOR);
        $this->failure = $failure;

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString(
            'Quelora Comments: Akismet gave no verdict, comment accepted. ' . $logged,
            $log
        );
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('Private words', $log);
        $this->assertStringNotContainsString(self::SPAM_AUTHOR, $log);
    }

    public function test_without_a_key_nothing_is_asked(): void
    {
        delete_option('wordpress_api_key');
        $this->nameProfile(self::SPAM_AUTHOR);

        $this->assertSame(201, $this->create('Buy cheap watches now')->get_status());
        $this->assertSame([], $this->requests);
    }

    public function test_without_the_akismet_plugin_nothing_is_asked(): void
    {
        $filter = new AkismetSpamFilter(
            'Quelora_Tests_Inactive_Akismet',
            static fn (int $userId): string => self::SPAM_AUTHOR,
            static fn (): array => ['blog' => home_url(), 'blog_lang' => get_locale(), 'blog_charset' => 'UTF-8'],
            static fn (): bool => true,
            static function (string $line): void {
                error_log($line);
            }
        );

        $spam = $filter->isSpam('Buy cheap watches now', false, null, new CommentSender(1, '192.0.2.10', '', ''));

        $this->assertFalse($spam);
        $this->assertSame([], $this->requests);
        $this->assertSame('', (string) file_get_contents($this->log));
    }

    public function test_edits_are_not_checked(): void
    {
        $this->nameProfile(self::SPAM_AUTHOR);
        $this->fresh('COMMENT_ID');

        $edited = $this->send('comments/edit');

        $this->assertSame(200, $edited->status);
        $this->assertSame([], $this->requests);
    }

    public function test_banned_words_refuse_before_akismet_and_spam_before_the_language_model(): void
    {
        if (!FakeAiProvider::available()) {
            $this->markTestSkipped(FakeAiProvider::ABSENT);
        }
        (new SitePostConfigStore(new WordPressOptionStore()))->save(['moderation' => ['banned_words' => ['oferta']]]);
        $this->newRequest();
        $this->assertSame(self::BLOCKED, $this->body($this->create('Una oferta increíble')));
        $this->assertSame([], $this->requests, 'A text the local checks refuse never leaves the site.');

        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))->save([
            'moderation' => [
                'enabled' => true,
                'prompt' => 'Review "{text}".',
                'configJson' => ['timeout' => 5000],
                'failClosed' => true,
            ],
        ]);
        // The model of a provider that lives in the tests, through WordPress's AI Client; its request fails.
        FakeAiProvider::answers(new NetworkException('cURL error 28: Operation timed out'));
        $this->configurePost('{"moderation":{"enable_content_moderation":true}}');
        $this->nameProfile(self::SPAM_AUTHOR);
        $this->assertSame(self::BLOCKED, $this->body($this->create('Buy cheap watches now')));
        $this->assertSame(['rest.akismet.com'], $this->hosts());
        $this->assertSame([], FakeAiProvider::$requests, 'Spam spends no language model request.');

        $this->requests = [];
        $this->nameProfile('Fixture');
        $refused = $this->create('A perfectly friendly text');
        // The model's request fails, and this site fails closed: proof that the model was asked.
        $this->assertSame(['message' => 'Error analyzing moderation'], $this->body($refused));
        $this->assertSame(['rest.akismet.com'], $this->hosts());
        $this->assertSame(['Review "A perfectly friendly text".'], array_column(FakeAiProvider::$requests, 'prompt'));
    }

    /**
     * An answer as `wp_remote_post()` gives it.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private static function answer(int $status, string $body, array $headers = []): array
    {
        return [
            'headers' => $headers + ['content-type' => 'text/plain; charset=utf-8'],
            'body' => $body,
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * The parameters of a recorded request's form body.
     *
     * @return array<string, mixed>
     */
    private function parameters(int $index): array
    {
        parse_str((string) $this->requests[$index]['args']['body'], $parameters);

        return $parameters;
    }

    /**
     * The hosts of the recorded requests, in order.
     *
     * @return list<string>
     */
    private function hosts(): array
    {
        return array_map(
            static fn (array $request): string => (string) wp_parse_url($request['url'], PHP_URL_HOST),
            $this->requests
        );
    }

    /**
     * Names user 1's profile (given name only), the name Akismet gets as the author.
     */
    private function nameProfile(string $given): void
    {
        $this->assertNotFalse($this->db()->update(
            $this->table(TableRegistry::PROFILES),
            ['given_name' => $given, 'family_name' => null],
            ['_id' => $this->user1['profile']->id]
        ));
    }

    /**
     * Creates a comment on the scenario's post, as user 1 unless another token is given, from a browser on the post.
     */
    private function create(string $text, ?string $token = null): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            '/comments/' . $this->post->entity . '/comment',
            [
                'Authorization' => 'Bearer ' . ($token ?? $this->user1['token']),
                'User-Agent' => 'Synthetic Browser/1.0',
                'Referer' => 'https://example.test/a-post/',
            ],
            ['text' => $text]
        );
    }
}
