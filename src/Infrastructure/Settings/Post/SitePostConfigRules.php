<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Post;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsDate;
use Quelora\Comments\Infrastructure\Text\JsString;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * The strict validator applied when the site's post defaults (`quelora_post_config`) are saved: the original
 * `Client.path('postConfig').validate` (specs/admin-api.md §4.3, specs/data-model.md §11.3), with its messages.
 *
 * Unlike PostConfig::validate(), it rejects instead of repairing, and stops at the first error.
 */
final class SitePostConfigRules
{
    /**
     * @param array<mixed> $postConfig Decoded JSON object.
     *
     * @throws InvalidSettings With the original message.
     */
    public static function check(array $postConfig): void
    {
        $invalid = array_diff(array_map('strval', array_keys($postConfig)), array_keys(PostConfig::DEFAULTS));
        if ([] !== $invalid) {
            throw InvalidSettings::because('Invalid postConfig keys: ' . implode(', ', $invalid));
        }

        foreach ($postConfig as $key => $value) {
            self::checkKey((string) $key, $value, PostConfig::DEFAULTS[$key]);
        }
    }

    /**
     * @throws InvalidSettings
     */
    private static function checkKey(string $key, mixed $value, mixed $default): void
    {
        if ('visibility' === $key) {
            if (!in_array($value, ['public', 'private', 'followers'], true)) {
                throw InvalidSettings::because('Invalid value for visibility: ' . JsString::of($value));
            }
            return;
        }
        if ('category' === $key) {
            if (!is_string($value) || JsString::length($value) > 50) {
                throw InvalidSettings::because('Category must be a string with max length 50');
            }
            return;
        }
        if ('tags' === $key) {
            if (!self::isStringList($value, 30)) {
                throw InvalidSettings::because('Tags must be an array of strings with max length 30');
            }
            if (count((array) $value) > 10) {
                throw InvalidSettings::because('Maximum 10 tags allowed');
            }
            return;
        }
        if (is_string($default)) {
            if (!is_string($value)) {
                throw InvalidSettings::because(sprintf("'%s' must be a string", $key));
            }
            return;
        }
        if (!JsValue::isObject($value)) {
            throw InvalidSettings::because(sprintf("Configuration for '%s' must be an object", $key));
        }
        // Every remaining key has an object default (the original's last branch, an unexpected type, is unreachable).
        foreach ((array) $value as $sub => $subValue) {
            self::checkSubKey($key, (string) $sub, $subValue, (array) $default);
        }
    }

    /**
     * @param array<mixed> $default The default object of $key.
     *
     * @throws InvalidSettings
     */
    private static function checkSubKey(string $key, string $sub, mixed $value, array $default): void
    {
        if (!array_key_exists($sub, $default)) {
            throw InvalidSettings::because(sprintf('Invalid sub-key in %s: %s', $key, $sub));
        }
        $subDefault = $default[$sub];

        if (is_bool($subDefault)) {
            if (!is_bool($value)) {
                throw InvalidSettings::because(sprintf("'%s' in %s must be a boolean", $sub, $key));
            }
        } elseif (JsValue::isNumber($subDefault)) {
            if (!JsValue::isNumber($value) || $value < 0) {
                throw InvalidSettings::because(sprintf("'%s' in %s must be a non-negative number", $sub, $key));
            }
        } elseif (is_string($subDefault)) {
            self::checkStringSubKey($sub, $value);
        } elseif ('banned_words' === $sub && !self::isStringList($value, 50)) {
            throw InvalidSettings::because('Banned words must be an array of strings with max length 50');
        }
        // A null default (liveMode.startTime) has no rule.
    }

    /**
     * Rules of the sub-keys whose default is a string; the others (none today) are not checked.
     *
     * @throws InvalidSettings
     */
    private static function checkStringSubKey(string $sub, mixed $value): void
    {
        if ('post_language' === $sub && (!is_string($value) || JsString::length($value) > 10)) {
            throw InvalidSettings::because("'post_language' must be a string with max length 10");
        }
        if ('moderation_prompt' === $sub && (!is_string($value) || JsString::length($value) > 200)) {
            throw InvalidSettings::because("'moderation_prompt' must be a string with max length 200");
        }
        if (in_array($sub, ['scheduled_time', 'expire_at'], true) && (!is_string($value) || !JsDate::parses($value))) {
            throw InvalidSettings::because(sprintf("'%s' must be a valid date string", $sub));
        }
    }

    /**
     * `Array.isArray(v) && !v.some(s => typeof s !== 'string' || s.length > max)`.
     */
    private static function isStringList(mixed $value, int $max): bool
    {
        if (!JsValue::isArray($value)) {
            return false;
        }
        foreach ((array) $value as $item) {
            if (!is_string($item) || JsString::length($item) > $max) {
                return false;
            }
        }

        return true;
    }
}
