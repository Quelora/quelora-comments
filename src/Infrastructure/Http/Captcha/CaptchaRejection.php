<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Captcha;

use Quelora\Comments\Infrastructure\Http\ErrorResponse;
use WP_REST_Response;

/**
 * The original captcha answers (specs/public-api.md §2.5), all of shape A, for the CaptchaCheck implementations.
 *
 * A failed verification answers 403 instead of the original 401 (decision D5): the widget treats any 401 as an
 * expired session and logs the user out. The original's 500 answers are not used: `Invalid credentials JSON format`
 * belonged to reCAPTCHA Enterprise (out of scope, decision D29), and a verification that cannot run is refused with
 * 403 like a failed one (fail closed, specs/services.md §12.2).
 */
final class CaptchaRejection
{
    /**
     * Captcha enabled and no `X-Captcha-Token` header.
     */
    public static function tokenRequired(): WP_REST_Response
    {
        return ErrorResponse::message(400, 'CAPTCHA token is required');
    }

    /**
     * Captcha enabled without a provider.
     */
    public static function providerRequired(): WP_REST_Response
    {
        return ErrorResponse::message(400, 'CAPTCHA provider is required');
    }

    /**
     * The token was refused, or could not be verified.
     *
     * @param string $error The provider's error codes, or a text naming the check that failed.
     */
    public static function failed(string $error = 'Invalid CAPTCHA token'): WP_REST_Response
    {
        return new WP_REST_Response(['message' => 'CAPTCHA verification failed', 'error' => $error], 403);
    }
}
