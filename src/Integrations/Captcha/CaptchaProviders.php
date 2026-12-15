<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * The captcha providers the plugin implements (decision D29), by the `captcha.provider` setting, and their limits.
 *
 * The original set no timeout. A comment waits for the provider, and the widget gives up on a comment after 15 s
 * (decision D41) with the moderation checks still to come, so the default is 5 s (specs/services.md §12.2),
 * adjustable with the `quelora_comments_captcha_timeout` filter between MIN_TIMEOUT and MAX_TIMEOUT. The reCAPTCHA
 * minimum score is adjustable with the `quelora_comments_recaptcha_min_score` filter, from 0 to 1.
 */
final class CaptchaProviders
{
    /** The filter that adjusts the timeout, in seconds. */
    public const TIMEOUT_FILTER = 'quelora_comments_captcha_timeout';

    /** The filter that adjusts the lowest reCAPTCHA score that passes. */
    public const MIN_SCORE_FILTER = 'quelora_comments_recaptcha_min_score';

    /** Seconds a provider has to answer by default. */
    public const DEFAULT_TIMEOUT = 5.0;

    /** Shortest timeout the filter may set. */
    public const MIN_TIMEOUT = 1.0;

    /** Longest timeout the filter may set: well under the widget's 15 s. */
    public const MAX_TIMEOUT = 10.0;

    /**
     * The verifier of each provider, by its `captcha.provider` value.
     *
     * @param RemoteHttp $http     The transport.
     * @param mixed      $timeout  Seconds, as the filter returned them: a number is kept within the bounds, anything
     *                             else is the default.
     * @param mixed      $minScore The reCAPTCHA minimum score, as the filter returned it: a number is kept between
     *                             0 and 1, anything else is the default.
     * @param (\Closure(): list<string>)|null $hosts The host names an answer may name (CaptchaHosts::current());
     *                             null compares none.
     * @return array<string, CaptchaVerifier>
     */
    public static function verifiers(
        RemoteHttp $http,
        mixed $timeout,
        mixed $minScore,
        ?\Closure $hosts = null
    ): array {
        $seconds = self::bounded($timeout, self::DEFAULT_TIMEOUT, self::MIN_TIMEOUT, self::MAX_TIMEOUT);

        return [
            'turnstile' => new TurnstileVerifier($http, $seconds, $hosts),
            'recaptcha' => new RecaptchaVerifier(
                $http,
                $seconds,
                self::bounded($minScore, RecaptchaVerifier::DEFAULT_MIN_SCORE, 0.0, 1.0),
                $hosts
            ),
        ];
    }

    /**
     * A filtered number within the bounds; the default when it is not a number.
     */
    private static function bounded(mixed $value, float $default, float $min, float $max): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return $default;
        }
        $number = (float) $value;

        return is_nan($number) ? $default : max($min, min($max, $number));
    }
}
