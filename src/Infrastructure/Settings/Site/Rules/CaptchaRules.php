<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Crypto\Secret;
use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * `Client.methods.validateCaptcha`.
 *
 * Its own `captcha.enabled must be a boolean` rule is left out: the generic module check rejects a non-boolean
 * `enabled` first, with its own message, so the original never reaches it.
 */
final class CaptchaRules implements ModuleRules
{
    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        if (array_key_exists('provider', $module) && !in_array($module['provider'], ['turnstile', 'recaptcha'], true)) {
            throw InvalidSettings::because('captcha.provider must be either "turnstile" or "recaptcha"');
        }
        if (true === ($module['enabled'] ?? null)) {
            $siteKey = $module['siteKey'] ?? null;
            if (!is_string($siteKey) || '' === $siteKey || Limits::longerThan($siteKey, 250)) {
                throw InvalidSettings::because(
                    'captcha.siteKey must be a non-empty string with max length 250 when enabled'
                );
            }
        }
        if (array_key_exists('credentialsJson', $module)) {
            self::checkCredentialsJson($module['credentialsJson']);
        }
    }

    /**
     * @throws InvalidSettings
     */
    private static function checkCredentialsJson(mixed $value): void
    {
        if (!is_string($value)) {
            throw InvalidSettings::because('captcha.credentialsJson must be a string');
        }
        if (Limits::longerThan($value, 5000)) {
            throw InvalidSettings::because('captcha.credentialsJson cannot exceed 5000 characters');
        }
        // The mask the admin API sends back for an untouched secret is not JSON (specs/admin-api.md §5.2).
        if ('' !== $value && !Secret::isMask($value) && !self::isJson($value)) {
            throw InvalidSettings::because('captcha.credentialsJson must be a valid JSON string');
        }
    }

    private static function isJson(string $value): bool
    {
        json_decode($value);

        return JSON_ERROR_NONE === json_last_error();
    }
}
