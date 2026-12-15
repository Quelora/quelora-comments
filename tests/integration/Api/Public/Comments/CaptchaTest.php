<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Public\Comments;

use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Integrations\Captcha\CaptchaHosts;
use Quelora\Comments\Integrations\Captcha\CaptchaProviders;
use Quelora\Comments\Plugin;
use WP_Error;
use WP_REST_Response;

/**
 * The captcha check of comment and reply creation through the public API (specs/public-api.md §2.5,
 * specs/services.md §12, decisions D5, D29), with the check the plugin builds and the providers' recorded answers
 * (tests/fixtures/captcha/) served by `pre_http_request`: nothing reaches the network.
 *
 * Captcha off asks nothing; on, a missing token is 400, a refused token 403 with the provider's error codes, a valid
 * one creates the comment; a provider without a verdict refuses the comment (fail closed) and logs the failure
 * without the token, the key or the address.
 */
final class CaptchaTest extends CommentsTestCase
{
    private const SECRET = 'test-captcha-secret';

    private const TOKEN = 'synthetic-captcha-token';

    private const REQUIRED = ['message' => 'CAPTCHA token is required'];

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
        // The recorded answers name the synthetic host `example.test`; the tests site is `example.org` (finding S-18).
        add_filter(CaptchaHosts::FILTER, [$this, 'withFixtureHost']);
        $this->log = (string) tempnam(sys_get_temp_dir(), 'qlc-captcha-log');
        $this->previousLog = (string) ini_set('error_log', $this->log);
        $this->answerWith('turnstile-success.json');
        $this->useSiteCaptcha();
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

    public function test_with_captcha_off_nothing_is_asked(): void
    {
        $this->saveCaptcha(['enabled' => false, 'provider' => 'turnstile', 'siteKey' => 'k', 'secretKey' => 's']);

        $this->assertSame(201, $this->create('Hello without a captcha', null)->get_status());
        $this->assertSame(201, $this->create('Hello with a stray token')->get_status());
        $this->assertSame([], $this->requests);
    }

    public function test_without_a_token_the_comment_and_the_reply_are_refused(): void
    {
        $this->saveTurnstile();
        $posts = $this->postComments();

        foreach ([null, ''] as $token) {
            $response = $this->create('Hello', $token);
            $this->assertSame(400, $response->get_status());
            $this->assertSame(self::REQUIRED, $this->body($response));
        }
        $reply = $this->reply('A reply', null);
        $this->assertSame(400, $reply->get_status());
        $this->assertSame(self::REQUIRED, $this->body($reply));
        $this->assertSame($posts, $this->postComments());
        $this->assertSame([], $this->requests);
    }

    public function test_a_refused_token_answers_403_with_the_providers_error(): void
    {
        $this->saveTurnstile();
        $this->answerWith('turnstile-invalid.json');
        $posts = $this->postComments();

        $response = $this->create('Hello');

        $this->assertSame(403, $response->get_status());
        $this->assertSame(
            ['message' => 'CAPTCHA verification failed', 'error' => 'invalid-input-response'],
            $this->body($response)
        );
        $this->assertSame($posts, $this->postComments());
        $this->assertCount(1, $this->requests);
        $request = $this->requests[0];
        $this->assertSame('https://challenges.cloudflare.com/turnstile/v0/siteverify', $request['url']);
        $this->assertSame('POST', $request['args']['method']);
        $this->assertEquals(CaptchaProviders::DEFAULT_TIMEOUT, $request['args']['timeout']);
        $this->assertSame('application/x-www-form-urlencoded', $request['args']['headers']['Content-Type']);
        parse_str((string) $request['args']['body'], $fields);
        // The address is the pipeline's, never a client header such as X-IP.
        $this->assertSame(['secret' => self::SECRET, 'response' => self::TOKEN, 'remoteip' => self::IP], $fields);
        $this->assertSame('', (string) file_get_contents($this->log));
    }

    public function test_a_valid_token_creates_the_comment_and_the_reply(): void
    {
        $this->saveTurnstile();
        $posts = $this->postComments();

        $response = $this->create('Hello with a valid captcha');

        $this->assertSame(201, $response->get_status());
        $this->assertSame('Hello with a valid captcha', $this->body($response)['comment']['text']);
        $this->assertSame($posts + 1, $this->postComments());
        $this->assertSame(201, $this->reply('A reply with a valid captcha')->get_status());
        $this->assertCount(2, $this->requests);
    }

    public function test_recaptcha_checks_the_score(): void
    {
        $this->saveCaptcha(['provider' => 'recaptcha']);
        $this->answerWith('recaptcha-success.json');

        $this->assertSame(201, $this->create('Hello with a good score')->get_status());
        $this->assertSame('https://www.google.com/recaptcha/api/siteverify', $this->requests[0]['url']);

        $this->answerWith('recaptcha-low-score.json');
        $response = $this->create('Hello with a low score');

        $this->assertSame(403, $response->get_status());
        $this->assertSame(['message' => 'CAPTCHA verification failed', 'error' => 'low-score'], $this->body($response));
    }

    public function test_an_answer_for_another_host_is_refused(): void
    {
        // Finding S-18: a token solved on another site's page does not pass, with either provider.
        remove_filter(CaptchaHosts::FILTER, [$this, 'withFixtureHost']);
        $mismatch = ['message' => 'CAPTCHA verification failed', 'error' => 'hostname-mismatch'];
        $this->saveTurnstile();
        $turnstile = $this->create('Hello from elsewhere');
        $this->saveCaptcha(['provider' => 'recaptcha']);
        $this->answerWith('recaptcha-success.json');
        $recaptcha = $this->create('Hello from elsewhere again');

        $this->assertSame([403, $mismatch], [$turnstile->get_status(), $this->body($turnstile)]);
        $this->assertSame([403, $mismatch], [$recaptcha->get_status(), $this->body($recaptcha)]);

        // The site's own host passes without the filter.
        $this->answer = [
            'response' => ['code' => 200, 'message' => 'OK'],
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'cookies' => [],
            'filename' => null,
            'body' => (string) wp_json_encode([
                'success' => true,
                'hostname' => (string) wp_parse_url(home_url(), PHP_URL_HOST),
                'score' => 0.9,
                'action' => 'submit',
            ]),
        ];
        $this->assertSame(201, $this->create('Hello from home')->get_status());
    }

    /**
     * The `quelora_comments_captcha_hostnames` filter of these tests: adds the recorded answers' host.
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    public function withFixtureHost(array $hosts): array
    {
        return [...$hosts, 'example.test'];
    }

    public function test_the_filters_set_the_timeout_and_the_minimum_score(): void
    {
        add_filter(CaptchaProviders::TIMEOUT_FILTER, static fn (): int => 3);
        add_filter(CaptchaProviders::MIN_SCORE_FILTER, static fn (): float => 0.05);
        $this->useSiteCaptcha();
        $this->saveCaptcha(['provider' => 'recaptcha']);
        $this->answerWith('recaptcha-low-score.json');

        $this->assertSame(201, $this->create('Hello with a low score')->get_status());
        $this->assertEquals(3.0, $this->requests[0]['args']['timeout']);
    }

    public function test_without_a_verdict_the_comment_is_refused_and_the_failure_logged(): void
    {
        $this->saveTurnstile();
        $this->answer = new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 5001 ms');
        $posts = $this->postComments();

        $response = $this->create('Hello');

        $this->assertSame(403, $response->get_status());
        $this->assertSame(
            ['message' => 'CAPTCHA verification failed', 'error' => 'Turnstile verification failed'],
            $this->body($response)
        );
        $this->assertSame($posts, $this->postComments());
        $this->assertLogged('Turnstile: http_request_failed: cURL error 28');

        $this->answerWith('proxy-error.html', 502);
        $this->assertSame(403, $this->create('Hello')->get_status());
        $this->assertLogged('Turnstile: HTTP 502.');
    }

    public function test_without_a_secret_key_nothing_is_asked_and_the_comment_is_refused(): void
    {
        $this->saveCaptcha(['secretKey' => '']);

        $response = $this->create('Hello');

        $this->assertSame(403, $response->get_status());
        $this->assertSame(
            ['message' => 'CAPTCHA verification failed', 'error' => 'Turnstile secret key is required.'],
            $this->body($response)
        );
        $this->assertSame([], $this->requests);
        $this->assertLogged('Turnstile: no secret key is set.');
    }

    public function test_a_secret_key_that_cannot_be_decrypted_is_a_missing_one(): void
    {
        $this->saveTurnstile();
        // A cipher written with another key, as after a salt rotation: the stored JSON keeps its shape.
        $settings = json_decode((string) get_option(OptionNames::SETTINGS), true);
        $this->assertIsArray($settings);
        $settings['captcha']['secretKeyCipher'] = str_repeat('0', 32) . ':' . str_repeat('ab', 32);
        update_option(OptionNames::SETTINGS, (string) wp_json_encode($settings));

        $response = $this->create('Hello');

        $this->assertSame(403, $response->get_status());
        $this->assertSame('Turnstile secret key is required.', $this->body($response)['error']);
        $this->assertSame([], $this->requests);
        $this->assertLogged('Turnstile: the stored secret key cannot be decrypted');
    }

    /**
     * Serves the next requests with the captcha check the plugin builds, filters applied.
     */
    private function useSiteCaptcha(): void
    {
        $this->captcha = Plugin::captcha($this->store());
        $this->newRequest();
    }

    /**
     * Saves Turnstile, on, with its keys.
     */
    private function saveTurnstile(): void
    {
        $this->saveCaptcha([]);
    }

    /**
     * Saves the site's `captcha` module (on, Turnstile, with keys, unless the values say otherwise), its secret key
     * encrypted.
     *
     * @param array<string, mixed> $values
     */
    private function saveCaptcha(array $values): void
    {
        $this->store()->save([
            'captcha' => $values + [
                'enabled' => true,
                'provider' => 'turnstile',
                'siteKey' => 'test-site-key',
                'secretKey' => self::SECRET,
            ],
        ]);
    }

    private function store(): SiteSettingsStore
    {
        return new SiteSettingsStore(new WordPressOptionStore(), new SecretCipher(new WordPressKeySource()));
    }

    /**
     * Answers every provider request with a recorded body.
     */
    private function answerWith(string $fixture, int $status = 200): void
    {
        $this->answer = [
            'headers' => ['content-type' => 'application/json; charset=UTF-8'],
            'body' => (string) file_get_contents(dirname(__DIR__, 4) . '/fixtures/captcha/' . $fixture),
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /**
     * The log holds the line of a check that could not run, and never the token or the secret key.
     */
    private function assertLogged(string $failure): void
    {
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString(
            'Quelora Comments: the captcha could not be verified, request refused. ' . $failure,
            $log
        );
        $this->assertStringNotContainsString(self::SECRET, $log);
        $this->assertStringNotContainsString(self::TOKEN, $log);
        $this->assertStringNotContainsString(self::IP, $log);
    }

    /**
     * Creates a comment as user 1 on the scenario's post, with a captcha token unless it is null.
     */
    private function create(string $text, ?string $token = self::TOKEN): WP_REST_Response
    {
        return $this->submit('/comments/' . $this->post->entity . '/comment', $text, $token);
    }

    /**
     * Replies as user 1 to the scenario's comment, with a captcha token unless it is null.
     */
    private function reply(string $text, ?string $token = self::TOKEN): WP_REST_Response
    {
        return $this->submit(
            '/comments/' . $this->post->entity . '/comment/' . $this->vars['COMMENT_ID'] . '/reply',
            $text,
            $token
        );
    }

    private function submit(string $path, string $text, ?string $token): WP_REST_Response
    {
        return $this->dispatch(
            'POST',
            $path,
            ['Authorization' => 'Bearer ' . $this->user1['token'], 'X-Captcha-Token' => $token],
            ['text' => $text]
        );
    }
}
