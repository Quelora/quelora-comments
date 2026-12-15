<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_Error;
use WP_REST_Response;

/**
 * Toxicity scoring of new comments, replies and edits through the public API (specs/services.md §5, decision D25),
 * with the providers' recorded answers (tests/fixtures/toxicity/) served by `pre_http_request`: nothing reaches the
 * network. A text at or above a threshold is refused with the original message; an accepted one keeps its scores;
 * a provider failure accepts the comment unscored and logs it without the key or the text.
 */
final class ToxicityTest extends CommentsTestCase
{
    private const KEY = 'test-perspective-key';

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
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-toxicity-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->answerWith('perspective-polite.json');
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

    public function test_a_comment_at_or_above_a_threshold_is_refused(): void
    {
        $this->savePerspective();
        $this->answerWith('perspective-toxic.json');
        $posts = $this->postComments();

        $response = $this->create('Synthetic toxic text');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(
            ['message' => 'Your comment has been blocked due to inappropriate content.'],
            $this->body($response)
        );
        $this->assertSame($posts, $this->postComments());
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('https://commentanalyzer.googleapis.com/v1alpha1/comments:analyze', $request['url']);
        $this->assertSame(self::KEY, $request['args']['headers']['x-goog-api-key']);
        $this->assertSame('POST', $request['args']['method']);
        $this->assertEquals(5.0, $request['args']['timeout']);
        $body = json_decode((string) $request['args']['body'], true);
        $this->assertSame(['text' => 'Synthetic toxic text'], $body['comment']);
        // The language is the site's (decision D13): the scenario's site speaks Spanish.
        $this->assertSame(['es'], $body['languages']);
        $this->assertTrue($body['doNotStore']);
    }

    public function test_a_comment_below_every_threshold_is_stored_with_its_scores(): void
    {
        $this->savePerspective();

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status());
        $comment = $this->body($response)['comment'];
        $this->assertSame([], preg_grep('/toxic/i', array_keys($comment)), 'The answer keeps its shape.');
        $row = $this->rowById($comment['_id']);
        $this->assertEqualsWithDelta(0.021186478, (float) $row['toxicity_score'], 1e-12);
        $this->assertSame(
            [
                'toxicity' => 0.021186478,
                'severe_toxicity' => 0.001077652,
                'obscene' => 0.014306456,
                'threat' => 0.006813395,
                'insult' => 0.009839714,
                'identity_attack' => 0.0030121624,
            ],
            json_decode((string) $row['toxicity_scores'], true)
        );
    }

    public function test_the_thresholds_are_the_sites(): void
    {
        $this->savePerspective(['toxicity' => 0.95, 'insult' => 0.9]);
        $this->answerWith('perspective-toxic.json');

        $response = $this->create('Synthetic toxic text');

        $this->assertSame(201, $response->get_status());
        $this->assertEqualsWithDelta(
            0.9208099,
            (float) $this->rowById($this->body($response)['comment']['_id'])['toxicity_score'],
            1e-12
        );
    }

    public function test_replies_and_edits_are_scored_too(): void
    {
        $this->savePerspective();
        $this->fresh('COMMENT_ID');

        $reply = $this->send('comments/reply');
        $edit = $this->send('comments/edit');

        $this->assertSame(201, $reply->status);
        $this->assertNotNull($this->rowById((string) $reply->body->comment->_id)['toxicity_score']);
        $this->assertSame(200, $edit->status);
        $this->assertNotNull($this->rowById($this->vars['COMMENT_ID'])['toxicity_scores']);

        $this->answerWith('perspective-toxic.json');
        $refused = $this->send('comments/edit');

        $this->assertSame(500, $refused->status);
        $this->assertEquals(
            (object) ['message' => 'Your comment has been blocked due to inappropriate content.'],
            $refused->body
        );
        $this->assertLessThan(0.8, (float) $this->rowById($this->vars['COMMENT_ID'])['toxicity_score']);
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function providerFailures(): iterable
    {
        yield 'timeout' => [null, 0];
        yield 'HTTP error' => ['perspective-error-403.json', 403];
        yield 'malformed answer' => ['perspective-malformed.json', 200];
    }

    /**
     * @dataProvider providerFailures
     */
    public function test_a_provider_failure_accepts_the_comment_unscored(?string $fixture, int $status): void
    {
        $this->savePerspective();
        if (null === $fixture) {
            $this->answer = new WP_Error(
                'http_request_failed',
                'cURL error 28: Operation timed out after 5000 milliseconds with 0 bytes received'
            );
        } else {
            $this->answerWith($fixture, $status);
        }

        $response = $this->create('Private words of an author');

        $this->assertSame(201, $response->get_status());
        $row = $this->rowById($this->body($response)['comment']['_id']);
        $this->assertNull($row['toxicity_score']);
        $this->assertNull($row['toxicity_scores']);
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('toxicity scoring failed, comment accepted unscored. Perspective: ', $log);
        $this->assertStringNotContainsString(self::KEY, $log);
        $this->assertStringNotContainsString('Private words', $log);
    }

    public function test_a_post_without_the_toxicity_filter_is_not_scored(): void
    {
        $this->savePerspective();
        $this->configurePost('{"moderation":{"enable_toxicity_filter":false}}');
        $this->answerWith('perspective-toxic.json');

        $response = $this->create('Synthetic toxic text');

        $this->assertSame(201, $response->get_status());
        $this->assertSame([], $this->requests);
        $this->assertNull($this->rowById($this->body($response)['comment']['_id'])['toxicity_score']);
    }

    public function test_without_key_or_url_nothing_is_scored(): void
    {
        $this->saveToxicity(['enabled' => true, 'provider' => 'Perspective']);

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(201, $response->get_status());
        $this->assertSame([], $this->requests);
    }

    public function test_detoxifi_gets_the_text_at_its_url_with_its_key(): void
    {
        $this->saveToxicity([
            'enabled' => true,
            'provider' => 'Detoxifi',
            'providerDetails' => [
                'Detoxifi' => ['apiKey' => 'test-detoxifi-key', 'url' => 'http://detoxify.internal.test:8000/moderate'],
            ],
        ]);
        $this->answerWith('detoxifi-toxic.json');

        $response = $this->create('Synthetic toxic text');

        $this->assertSame(500, $response->get_status());
        $this->assertSame('http://detoxify.internal.test:8000/moderate', $this->requests[0]['url']);
        $this->assertSame('Bearer test-detoxifi-key', $this->requests[0]['args']['headers']['Authorization']);
        $this->assertSame(
            ['text' => 'Synthetic toxic text', 'language' => 'es'],
            json_decode((string) $this->requests[0]['args']['body'], true)
        );
    }

    public function test_an_unknown_provider_refuses_the_comment(): void
    {
        // Fail closed, as the original (specs/services.md §5.3): the settings screen offers only the two providers.
        $this->saveToxicity(['enabled' => true, 'provider' => 'Confluence', 'apiKey' => 'test-legacy-key']);

        $response = $this->create('A perfectly friendly text');

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['message' => 'Error analyzing toxicity'], $this->body($response));
        $this->assertSame([], $this->requests);
    }

    /**
     * Saves an enabled Perspective configuration with its key, as the settings screen does.
     *
     * @param array<string, float> $thresholds Over the default 0.8 of every metric.
     */
    private function savePerspective(array $thresholds = []): void
    {
        $this->saveToxicity([
            'enabled' => true,
            'provider' => 'Perspective',
            'thresholds' => $thresholds + array_fill_keys(
                ['toxicity', 'severe_toxicity', 'obscene', 'threat', 'insult', 'identity_attack'],
                0.8
            ),
            'providerDetails' => [
                'Perspective' => ['apiKey' => self::KEY, 'url' => ''],
                'Detoxifi' => ['apiKey' => '', 'url' => ''],
            ],
        ]);
    }

    /**
     * Saves the site's `toxicity` module, its keys encrypted.
     *
     * @param array<string, mixed> $toxicity
     */
    private function saveToxicity(array $toxicity): void
    {
        (new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource())))
            ->save(['toxicity' => $toxicity]);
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
