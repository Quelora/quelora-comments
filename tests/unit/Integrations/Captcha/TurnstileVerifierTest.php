<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Captcha;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Captcha\CaptchaFailure;
use Quelora\Comments\Integrations\Captcha\TurnstileVerifier;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Cloudflare Turnstile's siteverify (specs/services.md §12.2) on recorded answers: the request it sends, the verdict
 * of each answer, and a failure (no verdict) for timeouts, HTTP errors and unreadable answers.
 */
final class TurnstileVerifierTest extends TestCase
{
    private const SECRET = 'test-turnstile-secret/+=';

    private const TOKEN = 'synthetic.turnstile-token_0123';

    public function testTheRequestIsAFormWithTheSecretTheTokenAndTheAddress(): void
    {
        $http = RecordedRemoteHttp::captcha('turnstile-success.json');

        (new TurnstileVerifier($http, 5.0))->verify(self::TOKEN, self::SECRET, '203.0.113.7');

        $this->assertSame(
            [
                [
                    'url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                    'headers' => [],
                    'body' => ['secret' => self::SECRET, 'response' => self::TOKEN, 'remoteip' => '203.0.113.7'],
                    'timeout' => 5.0,
                ],
            ],
            $http->requests
        );
    }

    public function testWithoutAnAddressNoneIsSent(): void
    {
        $http = RecordedRemoteHttp::captcha('turnstile-success.json');

        (new TurnstileVerifier($http, 2.5))->verify(self::TOKEN, self::SECRET, '');

        $this->assertSame(['secret' => self::SECRET, 'response' => self::TOKEN], $http->requests[0]['body']);
        $this->assertSame(2.5, $http->requests[0]['timeout']);
    }

    public function testAValidTokenPasses(): void
    {
        $verdict = (new TurnstileVerifier(RecordedRemoteHttp::captcha('turnstile-success.json'), 5.0))
            ->verify(self::TOKEN, self::SECRET, '');

        $this->assertTrue($verdict->passed);
        $this->assertSame('', $verdict->error);
    }

    public function testTheAnswersHostnameMustBeOneOfTheSites(): void
    {
        // Finding S-18. Host names compare without regard to case; an answer without one is not compared.
        $hosts = static fn (): array => ['example.test'];
        $answer = static fn (array $extra): RecordedRemoteHttp => RecordedRemoteHttp::body(
            (string) json_encode(['success' => true, 'error-codes' => []] + $extra)
        );

        $other = (new TurnstileVerifier($answer(['hostname' => 'attacker.test']), 5.0, $hosts))
            ->verify(self::TOKEN, self::SECRET, '');
        $mixedCase = (new TurnstileVerifier($answer(['hostname' => 'Example.TEST']), 5.0, $hosts))
            ->verify(self::TOKEN, self::SECRET, '');
        $none = (new TurnstileVerifier($answer([]), 5.0, $hosts))->verify(self::TOKEN, self::SECRET, '');

        $this->assertSame([false, 'hostname-mismatch'], [$other->passed, $other->error]);
        $this->assertTrue($mixedCase->passed);
        $this->assertTrue($none->passed);
    }

    public function testCloudflaresTestSecretsAreNotComparedWithTheSitesHosts(): void
    {
        // Cloudflare's test secrets answer with hostname example.com; a real secret still compares it.
        $hosts = static fn (): array => ['example.test'];
        $answer = static fn (): RecordedRemoteHttp => RecordedRemoteHttp::body(
            (string) json_encode(['success' => true, 'error-codes' => [], 'hostname' => 'example.com'])
        );

        foreach (TurnstileVerifier::TEST_SECRETS as $secret) {
            $verdict = (new TurnstileVerifier($answer(), 5.0, $hosts))->verify(self::TOKEN, $secret, '');
            $this->assertTrue($verdict->passed, $secret);
        }
        $real = (new TurnstileVerifier($answer(), 5.0, $hosts))->verify(self::TOKEN, self::SECRET, '');
        $this->assertSame([false, 'hostname-mismatch'], [$real->passed, $real->error]);
    }

    public function testATestSecretStillHonoursARefusal(): void
    {
        $verdict = (new TurnstileVerifier(RecordedRemoteHttp::body(
            (string) json_encode(['success' => false, 'error-codes' => ['invalid-input-response']])
        ), 5.0, static fn (): array => ['example.test']))->verify(self::TOKEN, TurnstileVerifier::TEST_SECRETS[1], '');

        $this->assertSame([false, 'invalid-input-response'], [$verdict->passed, $verdict->error]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'invalid token' => ['turnstile-invalid.json', 'invalid-input-response'];
        yield 'used or expired token' => ['turnstile-duplicate.json', 'timeout-or-duplicate'];
        yield 'several codes' => ['turnstile-bad-secret.json', 'invalid-input-secret, invalid-input-response'];
        yield 'no codes' => ['turnstile-no-codes.json', 'Turnstile verification failed'];
    }

    /**
     * @dataProvider refusals
     */
    public function testARefusedTokenCarriesTheProvidersErrorCodes(string $fixture, string $error): void
    {
        $verdict = (new TurnstileVerifier(RecordedRemoteHttp::captcha($fixture), 5.0))
            ->verify(self::TOKEN, self::SECRET, '');

        $this->assertFalse($verdict->passed);
        $this->assertSame($error, $verdict->error);
    }

    public function testOnlyPlainErrorCodesAreReturned(): void
    {
        $codes = ['bad-request', '<b>html</b>', 42, str_repeat('a', 65), 'a', 'b', 'c', 'd', 'e'];
        $http = RecordedRemoteHttp::body((string) json_encode(['success' => false, 'error-codes' => $codes]));

        $verdict = (new TurnstileVerifier($http, 5.0))->verify(self::TOKEN, self::SECRET, '');

        $this->assertSame('bad-request, a, b, c, d', $verdict->error);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 5001 ms'),
            'Turnstile: http_request_failed: cURL error 28: Operation timed out after 5001 ms',
        ];
        yield 'HTTP error with codes' => [
            RecordedRemoteHttp::captcha('turnstile-error-400.json', 400),
            'Turnstile: HTTP 400 (bad-request).',
        ];
        yield 'proxy page' => [RecordedRemoteHttp::captcha('proxy-error.html', 502), 'Turnstile: HTTP 502.'];
        yield 'no success flag' => [
            RecordedRemoteHttp::captcha('malformed.json'),
            'Turnstile: the answer has no success flag.',
        ];
        yield 'a list' => [RecordedRemoteHttp::captcha('list.json'), 'Turnstile: the answer has no success flag.'];
        yield 'not JSON' => [
            RecordedRemoteHttp::captcha('proxy-error.html'),
            'Turnstile: the answer has no success flag.',
        ];
        yield 'a string success flag' => [
            RecordedRemoteHttp::body('{"success":"true"}'),
            'Turnstile: the answer has no success flag.',
        ];
    }

    /**
     * @dataProvider failures
     */
    public function testNoVerdictIsAFailure(RecordedRemoteHttp $http, string $message): void
    {
        $this->expectException(CaptchaFailure::class);
        $this->expectExceptionMessage($message);

        (new TurnstileVerifier($http, 5.0))->verify(self::TOKEN, self::SECRET, '');
    }

    public function testAFailureNeverNamesTheSecret(): void
    {
        $http = RecordedRemoteHttp::failing('http_request_failed: echoed ' . self::SECRET);

        try {
            (new TurnstileVerifier($http, 5.0))->verify(self::TOKEN, self::SECRET, '');
            $this->fail('No failure.');
        } catch (CaptchaFailure $failure) {
            $this->assertSame('Turnstile: http_request_failed: echoed ***', $failure->getMessage());
        }
    }
}
