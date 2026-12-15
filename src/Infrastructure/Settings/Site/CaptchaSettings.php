<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Crypto\UndecryptableSecret;

/**
 * The `captcha` module: Cloudflare Turnstile or reCAPTCHA v3 (D29).
 */
final class CaptchaSettings extends ModuleSection
{
    /**
     * `turnstile` or `recaptcha`.
     */
    public function provider(): string
    {
        return $this->string(['provider'], 'turnstile');
    }

    /**
     * The public site key, sent to the widget.
     */
    public function siteKey(): string
    {
        return $this->string(['siteKey']);
    }

    /**
     * The secret key the server verifies tokens with.
     *
     * @throws UndecryptableSecret When the stored key cannot be decrypted.
     */
    public function secretKey(): Secret
    {
        return $this->secret('secretKey');
    }
}
