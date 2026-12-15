<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

/**
 * Classic Google reCAPTCHA v3 (decision D29) through its `siteverify` endpoint, with the site's secret key.
 *
 * A successful answer is refused with `low-score` when its `score` is below the minimum score (0.3 by default: the
 * score under which the original's reCAPTCHA Enterprise check aborted, specs/services.md §12.2). An answer without a
 * score comes from a key that is not a v3 key (a solved v2 challenge) and passes.
 *
 * The answer's `hostname` must be one of the site's (SiteVerify, finding S-18), which also covers a key whose domain
 * verification the site owner turned off; Google's test secret answers `testkey.google.com` and is not compared. The
 * `action` is not checked: the widget's action is set in the page (`captcha.options`, default `submit`).
 */
final class RecaptchaVerifier extends SiteVerify
{
    /** The siteverify endpoint. */
    public const URL = 'https://www.google.com/recaptcha/api/siteverify';

    /**
     * Google's test secret (a v2 key that passes every token, without a score).
     *
     * (Google's reCAPTCHA FAQ, "automated tests".)
     */
    public const TEST_SECRETS = ['6LeIxAcTAAAAAGG-vFI1TnRWxMZNFuojJ4WifJWe'];

    /** The minimum score by default. */
    public const DEFAULT_MIN_SCORE = 0.3;

    /**
     * @param RemoteHttp                  $http     The transport.
     * @param float                       $timeout  Seconds to wait for an answer.
     * @param float                       $minScore The lowest score that passes, from 0 to 1.
     * @param (\Closure(): list<string>)|null $hosts The accepted host names; null compares none.
     */
    public function __construct(RemoteHttp $http, float $timeout, private float $minScore, ?\Closure $hosts = null)
    {
        parent::__construct($http, $timeout, $hosts);
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'reCAPTCHA';
    }

    /**
     * {@inheritDoc}
     */
    protected function url(): string
    {
        return self::URL;
    }

    /**
     * {@inheritDoc}
     */
    protected function testSecrets(): array
    {
        return self::TEST_SECRETS;
    }

    /**
     * {@inheritDoc}
     */
    protected function judge(array $answer): CaptchaVerdict
    {
        $score = $answer['score'] ?? null;
        if ((is_int($score) || is_float($score)) && $score < $this->minScore) {
            return CaptchaVerdict::refuse('low-score');
        }

        return CaptchaVerdict::pass();
    }
}
