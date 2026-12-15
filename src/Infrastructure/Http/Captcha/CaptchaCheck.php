<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Captcha;

use WP_REST_Request;
use WP_REST_Response;

/**
 * The captcha step of the original (`captchaMiddleware`, specs/public-api.md §2.5), run after authentication on the
 * routes that declare it (comment and reply creation). The plugin's check is SiteCaptcha (Turnstile and classic
 * reCAPTCHA v3, decision D29).
 */
interface CaptchaCheck
{
    /**
     * Null when the request may proceed, otherwise the answer to send (built with CaptchaRejection).
     *
     * @param WP_REST_Request<array<string, mixed>> $request The request, carrying `X-Captcha-Token`.
     * @param string                                $ip      The client address to pass to the provider.
     */
    public function check(WP_REST_Request $request, string $ip): ?WP_REST_Response;
}
