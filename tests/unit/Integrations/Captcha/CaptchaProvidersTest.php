<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Captcha;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Captcha\CaptchaProviders;
use Quelora\Comments\Integrations\Captcha\RecaptchaVerifier;
use Quelora\Comments\Integrations\Captcha\TurnstileVerifier;
use Quelora\Comments\Tests\Unit\Doubles\RecordedRemoteHttp;

/**
 * The provider of each `captcha.provider` value and the bounds of the filtered timeout and minimum score.
 */
final class CaptchaProvidersTest extends TestCase
{
    public function testEachProviderValueHasItsVerifier(): void
    {
        $verifiers = CaptchaProviders::verifiers(RecordedRemoteHttp::body('{}'), 5.0, 0.3);

        $this->assertSame(['turnstile', 'recaptcha'], array_keys($verifiers));
        $this->assertInstanceOf(TurnstileVerifier::class, $verifiers['turnstile']);
        $this->assertInstanceOf(RecaptchaVerifier::class, $verifiers['recaptcha']);
        $this->assertSame('Turnstile', $verifiers['turnstile']->name());
        $this->assertSame('reCAPTCHA', $verifiers['recaptcha']->name());
    }

    /**
     * @return iterable<string, array{mixed, float}>
     */
    public static function timeouts(): iterable
    {
        yield 'the default' => [CaptchaProviders::DEFAULT_TIMEOUT, 5.0];
        yield 'a number within the bounds' => [3, 3.0];
        yield 'a numeric string' => ['7.5', 7.5];
        yield 'too short' => [0, 1.0];
        yield 'too long' => [60, 10.0];
        yield 'not a number' => ['soon', 5.0];
        yield 'NaN' => [NAN, 5.0];
    }

    /**
     * @dataProvider timeouts
     */
    public function testTheTimeoutIsKeptWithinItsBounds(mixed $filtered, float $seconds): void
    {
        $http = RecordedRemoteHttp::captcha('turnstile-success.json');

        CaptchaProviders::verifiers($http, $filtered, 0.3)['turnstile']->verify('t', 's', '');

        $this->assertSame($seconds, $http->requests[0]['timeout']);
    }

    /**
     * @return iterable<string, array{mixed, string, bool}>
     */
    public static function minScores(): iterable
    {
        yield 'the default refuses 0.1' => [RecaptchaVerifier::DEFAULT_MIN_SCORE, 'recaptcha-low-score.json', false];
        yield 'not a number is the default' => [null, 'recaptcha-low-score.json', false];
        yield 'below 0 is 0' => [-1, 'recaptcha-low-score.json', true];
        yield 'above 1 is 1' => [5, 'recaptcha-success.json', false];
        yield 'a numeric string' => ['0.05', 'recaptcha-low-score.json', true];
    }

    /**
     * @dataProvider minScores
     */
    public function testTheMinimumScoreIsKeptBetweenZeroAndOne(mixed $filtered, string $fixture, bool $passed): void
    {
        $verdict = CaptchaProviders::verifiers(RecordedRemoteHttp::captcha($fixture), 5.0, $filtered)['recaptcha']
            ->verify('t', 's', '');

        $this->assertSame($passed, $verdict->passed);
    }
}
