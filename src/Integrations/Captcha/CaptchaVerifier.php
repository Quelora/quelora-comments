<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Captcha;

/**
 * One captcha provider's server-side check of a token (decision D29).
 */
interface CaptchaVerifier
{
    /**
     * The provider's name, for error texts and the log: `Turnstile`, `reCAPTCHA`.
     */
    public function name(): string;

    /**
     * Asks the provider whether the token is valid.
     *
     * @param string $token  The token the widget sent in `X-Captcha-Token`.
     * @param string $secret The site's secret key, not empty.
     * @param string $ip     The client's address, or an empty string to send none.
     * @throws CaptchaFailure When the provider gave no verdict.
     */
    public function verify(string $token, string $secret, string $ip): CaptchaVerdict;
}
