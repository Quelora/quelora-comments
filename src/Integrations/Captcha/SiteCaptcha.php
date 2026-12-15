<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

use Closure;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaCheck;
use Quelora\Comments\Infrastructure\Http\Captcha\CaptchaRejection;
use Quelora\Comments\Infrastructure\Settings\Site\CaptchaSettings;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The captcha check of comment and reply creation with the site's saved `captcha` settings (`captchaMiddleware`,
 * specs/public-api.md §2.5, specs/services.md §12): Cloudflare Turnstile or classic reCAPTCHA v3 (decision D29).
 *
 * - Captcha off: the request passes, nothing is asked.
 * - No `X-Captcha-Token` header (or an empty one): 400 `CAPTCHA token is required`, as the original.
 * - No provider the plugin knows: 400 `CAPTCHA provider is required`.
 * - The provider refuses the token: 403 `CAPTCHA verification failed` with the provider's error codes (decision D5;
 *   the original answered 401, which the widget treats as an expired session).
 * - No secret key, or one that cannot be decrypted: 403 with `<provider> secret key is required.`, as the original's
 *   Turnstile check answered, and a log line for the administrator.
 * - No verdict (timeout, HTTP error, unreadable answer): 403 with `<provider> verification failed`, and a log line.
 *   Fail closed, as the original (specs/services.md §12.2).
 *
 * The provider receives the token, the secret key and the client's address as the pipeline resolved it
 * (`REMOTE_ADDR`, or the `quelora_comments_client_ip` filter behind a trusted proxy), never a client-supplied header
 * such as `X-IP` or `X-Real-IP`. Log lines name the provider and the failure only: no token, key or address.
 */
final class SiteCaptcha implements CaptchaCheck
{
    /** @var Closure(): CaptchaSettings */
    private Closure $settings;

    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param Closure(): CaptchaSettings     $settings  The saved settings, read when a request is checked.
     * @param array<string, CaptchaVerifier> $verifiers The verifier of each provider (CaptchaProviders::verifiers()).
     * @param Closure(string): void          $log       Receives a line about a check that could not run
     *                                                  (error_log in production).
     */
    public function __construct(Closure $settings, private array $verifiers, Closure $log)
    {
        $this->settings = $settings;
        $this->log = $log;
    }

    /**
     * {@inheritDoc}
     */
    public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response
    {
        $settings = ($this->settings)();
        if (!$settings->enabled()) {
            return null;
        }
        $token = $request->get_header('x-captcha-token');
        if (!is_string($token) || '' === $token) {
            return CaptchaRejection::tokenRequired();
        }
        $verifier = $this->verifiers[$settings->provider()] ?? null;
        if (null === $verifier) {
            return CaptchaRejection::providerRequired();
        }
        $secret = $this->secret($settings, $verifier->name());
        if ('' === $secret) {
            return CaptchaRejection::failed($verifier->name() . ' secret key is required.');
        }
        try {
            $verdict = $verifier->verify($token, $secret, $ip);
        } catch (CaptchaFailure $failure) {
            $this->unchecked($failure->getMessage());

            return CaptchaRejection::failed($verifier->name() . ' verification failed');
        }

        return $verdict->passed ? null : CaptchaRejection::failed($verdict->error);
    }

    /**
     * The secret key, or an empty string (logged) when none is set or it cannot be decrypted.
     */
    private function secret(CaptchaSettings $settings, string $name): string
    {
        try {
            $secret = $settings->secretKey();
        } catch (UndecryptableSecret) {
            $this->unchecked($name . ': the stored secret key cannot be decrypted; enter it again in the settings.');

            return '';
        }
        if (!$secret->hasValue()) {
            $this->unchecked($name . ': no secret key is set.');

            return '';
        }

        return $secret->reveal();
    }

    /**
     * Logs a check that could not run; the request is refused.
     */
    private function unchecked(string $failure): void
    {
        ($this->log)('Quelora Comments: the captcha could not be verified, request refused. ' . $failure);
    }
}
