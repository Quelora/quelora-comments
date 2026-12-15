<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Captcha;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Captcha\CaptchaFailure;
use Quelora\Comments\Integrations\Captcha\RecaptchaVerifier;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * Classic reCAPTCHA v3's siteverify (decision D29) on recorded answers: the request it sends, the minimum score, the
 * provider's refusals, and a failure (no verdict) for timeouts, HTTP errors and unreadable answers.
 */
final class RecaptchaVerifierTest extends TestCase
{
    private const SECRET = 'test-recaptcha-secret';

    private const TOKEN = 'synthetic-recaptcha-token';

    public function testTheRequestIsAFormWithTheSecretTheTokenAndTheAddress(): void
    {
        $http = RecordedRemoteHttp::captcha('recaptcha-success.json');

        (new RecaptchaVerifier($http, 5.0, 0.3))->verify(self::TOKEN, self::SECRET, '2001:db8::7');

        $this->assertSame(
            [
                [
                    'url' => 'https://www.google.com/recaptcha/api/siteverify',
                    'headers' => [],
                    'body' => ['secret' => self::SECRET, 'response' => self::TOKEN, 'remoteip' => '2001:db8::7'],
                    'timeout' => 5.0,
                ],
            ],
            $http->requests
        );
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function passes(): iterable
    {
        yield 'high score' => ['recaptcha-success.json', 0.3];
        yield 'score at the minimum' => ['recaptcha-at-threshold.json', 0.3];
        yield 'low score with no minimum' => ['recaptcha-low-score.json', 0.0];
        yield 'another action' => ['recaptcha-other-action.json', 0.5];
        yield 'no score (a v2 key)' => ['recaptcha-no-score.json', 0.9];
    }

    /**
     * @dataProvider passes
     */
    public function testAValidTokenAtOrAboveTheMinimumScorePasses(string $fixture, float $minScore): void
    {
        $verdict = (new RecaptchaVerifier(RecordedRemoteHttp::captcha($fixture), 5.0, $minScore))
            ->verify(self::TOKEN, self::SECRET, '');

        $this->assertTrue($verdict->passed);
    }

    /**
     * @return iterable<string, array{string, float, string}>
     */
    public static function refusals(): iterable
    {
        yield 'low score' => ['recaptcha-low-score.json', 0.3, 'low-score'];
        yield 'below a raised minimum' => ['recaptcha-success.json', 0.95, 'low-score'];
        yield 'invalid token' => ['recaptcha-invalid.json', 0.3, 'invalid-input-response'];
        yield 'used or expired token' => ['recaptcha-duplicate.json', 0.3, 'timeout-or-duplicate'];
        yield 'no codes' => ['turnstile-no-codes.json', 0.3, 'reCAPTCHA verification failed'];
    }

    /**
     * @dataProvider refusals
     */
    public function testARefusedTokenSaysWhy(string $fixture, float $minScore, string $error): void
    {
        $verdict = (new RecaptchaVerifier(RecordedRemoteHttp::captcha($fixture), 5.0, $minScore))
            ->verify(self::TOKEN, self::SECRET, '');

        $this->assertFalse($verdict->passed);
        $this->assertSame($error, $verdict->error);
    }

    public function testAnAnswerForAnotherHostIsRefused(): void
    {
        // Finding S-18: the answer names the page the token was solved on.
        $hosts = static fn (): array => ['example.test'];
        $other = (new RecaptchaVerifier(RecordedRemoteHttp::captcha('recaptcha-other-action.json'), 5.0, 0.3, $hosts))
            ->verify(self::TOKEN, self::SECRET, '');
        $own = (new RecaptchaVerifier(RecordedRemoteHttp::captcha('recaptcha-success.json'), 5.0, 0.3, $hosts))
            ->verify(self::TOKEN, self::SECRET, '');
        $elsewhere = (new RecaptchaVerifier(
            RecordedRemoteHttp::captcha('recaptcha-success.json'),
            5.0,
            0.3,
            static fn (): array => ['other.example.test']
        ))->verify(self::TOKEN, self::SECRET, '');

        $this->assertSame([false, 'hostname-mismatch'], [$other->passed, $other->error]);
        $this->assertTrue($own->passed);
        $this->assertSame('hostname-mismatch', $elsewhere->error);
    }

    public function testGooglesTestSecretIsNotComparedWithTheSitesHosts(): void
    {
        // Google's test secret answers with hostname testkey.google.com and no score.
        $answer = static fn (): RecordedRemoteHttp => RecordedRemoteHttp::body(
            (string) json_encode(['success' => true, 'hostname' => 'testkey.google.com'])
        );
        $hosts = static fn (): array => ['example.test'];

        $test = (new RecaptchaVerifier($answer(), 5.0, 0.3, $hosts))
            ->verify(self::TOKEN, RecaptchaVerifier::TEST_SECRETS[0], '');
        $real = (new RecaptchaVerifier($answer(), 5.0, 0.3, $hosts))->verify(self::TOKEN, self::SECRET, '');

        $this->assertTrue($test->passed);
        $this->assertSame([false, 'hostname-mismatch'], [$real->passed, $real->error]);
    }

    public function testTheHostnameIsComparedBeforeTheScore(): void
    {
        $verdict = (new RecaptchaVerifier(
            RecordedRemoteHttp::captcha('recaptcha-low-score.json'),
            5.0,
            0.3,
            static fn (): array => ['elsewhere.test']
        ))->verify(self::TOKEN, self::SECRET, '');

        $this->assertSame('hostname-mismatch', $verdict->error);
    }

    /**
     * @return iterable<string, array{RecordedRemoteHttp, string}>
     */
    public static function failures(): iterable
    {
        yield 'timeout' => [
            RecordedRemoteHttp::failing('http_request_failed: cURL error 28: Operation timed out after 5001 ms'),
            'reCAPTCHA: http_request_failed: cURL error 28',
        ];
        yield 'HTTP error' => [RecordedRemoteHttp::captcha('proxy-error.html', 502), 'reCAPTCHA: HTTP 502.'];
        yield 'no success flag' => [RecordedRemoteHttp::captcha('malformed.json'), 'reCAPTCHA: the answer has no'];
        yield 'not JSON' => [RecordedRemoteHttp::captcha('proxy-error.html'), 'reCAPTCHA: the answer has no'];
    }

    /**
     * @dataProvider failures
     */
    public function testNoVerdictIsAFailure(RecordedRemoteHttp $http, string $message): void
    {
        $this->expectException(CaptchaFailure::class);
        $this->expectExceptionMessage($message);

        (new RecaptchaVerifier($http, 5.0, 0.3))->verify(self::TOKEN, self::SECRET, '');
    }
}
