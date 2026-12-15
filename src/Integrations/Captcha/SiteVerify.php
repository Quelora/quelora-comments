<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

use Quelora\Comments\Infrastructure\Http\Remote\RemoteFailure;
use Quelora\Comments\Infrastructure\Http\Remote\RemoteHttp;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are logged, never output.

/**
 * The `siteverify` call Cloudflare Turnstile and classic reCAPTCHA share: a form POST of `secret`, `response` and,
 * when known, `remoteip`, answered with a JSON object whose boolean `success` is the verdict and whose `error-codes`
 * explain a refusal (specs/services.md §12.2).
 *
 * - `success` true: refused with `hostname-mismatch` when the answer names a `hostname` that is not one of the site's
 *   (CaptchaHosts, finding S-18), so a token solved on another site's page does not pass; then the subclass may still
 *   refuse (reCAPTCHA's score). Both providers always name the host; an answer without one is not compared. With
 *   one of the provider's documented test secrets the host is not compared either: their answers name a placeholder
 *   host (`example.com`, `testkey.google.com`), never the site's, and they pass any token anyway.
 * - `success` false: refused with the error codes joined by `, `, or `<name> verification failed` without codes, as
 *   the original answered for Turnstile.
 * - No answer, an HTTP status other than 2xx, or a body without a boolean `success`: CaptchaFailure.
 */
abstract class SiteVerify implements CaptchaVerifier
{
    /** Error codes longer than this, or with other characters than letters, digits, `-` and `_`, are dropped. */
    private const ERROR_CODE = '/^[A-Za-z0-9_-]{1,64}$/';

    /** At most this many error codes are returned. */
    private const MAX_ERROR_CODES = 5;

    /** The refusal of an answer that names another site's host. */
    public const HOSTNAME_MISMATCH = 'hostname-mismatch';

    /**
     * @param RemoteHttp                  $http    The transport.
     * @param float                       $timeout Seconds to wait for an answer.
     * @param (\Closure(): list<string>)|null $hosts The accepted host names, lowercase (CaptchaHosts::current());
     *                                             null compares none.
     */
    public function __construct(private RemoteHttp $http, private float $timeout, private ?\Closure $hosts = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function verify(string $token, string $secret, string $ip): CaptchaVerdict
    {
        $fields = ['secret' => $secret, 'response' => $token];
        if ('' !== $ip) {
            $fields['remoteip'] = $ip;
        }
        try {
            $response = $this->http->postForm($this->url(), $fields, $this->timeout);
        } catch (RemoteFailure $failure) {
            throw new CaptchaFailure($this->name() . ': ' . str_replace($secret, '***', $failure->getMessage()));
        }
        $answer = $response->json();
        if (!$response->successful()) {
            $codes = null === $answer ? '' : self::errorCodes($answer);
            throw new CaptchaFailure(
                sprintf('%s: HTTP %d%s.', $this->name(), $response->status, '' === $codes ? '' : ' (' . $codes . ')')
            );
        }
        if (null === $answer || !is_bool($answer['success'] ?? null)) {
            throw new CaptchaFailure($this->name() . ': the answer has no success flag.');
        }
        if (!$answer['success']) {
            $codes = self::errorCodes($answer);

            return CaptchaVerdict::refuse('' === $codes ? $this->name() . ' verification failed' : $codes);
        }
        if (!in_array($secret, $this->testSecrets(), true) && !$this->hostAccepted($answer['hostname'] ?? null)) {
            return CaptchaVerdict::refuse(self::HOSTNAME_MISMATCH);
        }

        return $this->judge($answer);
    }

    /**
     * Whether the answer's `hostname` is one of the site's, or there is nothing to compare.
     */
    private function hostAccepted(mixed $hostname): bool
    {
        if (null === $this->hosts || !is_string($hostname) || '' === $hostname) {
            return true;
        }

        return in_array(strtolower($hostname), ($this->hosts)(), true);
    }

    /**
     * The provider's documented test secrets, whose answers name a placeholder host instead of the site's.
     *
     * @return list<string>
     */
    protected function testSecrets(): array
    {
        return [];
    }

    /**
     * The provider's `siteverify` endpoint.
     */
    abstract protected function url(): string;

    /**
     * The verdict on an answer whose `success` is true.
     *
     * @param array<mixed> $answer The decoded answer.
     */
    abstract protected function judge(array $answer): CaptchaVerdict;

    /**
     * The answer's error codes joined by `, `, or an empty string.
     *
     * @param array<mixed> $answer The decoded answer.
     */
    private static function errorCodes(array $answer): string
    {
        $codes = $answer['error-codes'] ?? null;
        if (!is_array($codes)) {
            return '';
        }
        $kept = array_filter(
            $codes,
            static fn (mixed $code): bool => is_string($code) && 1 === preg_match(self::ERROR_CODE, $code)
        );

        return implode(', ', array_slice(array_values($kept), 0, self::MAX_ERROR_CODES));
    }
}
