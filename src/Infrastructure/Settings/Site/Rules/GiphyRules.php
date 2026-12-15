<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the API layer escapes these messages.

/**
 * `Client.methods.validateGiphy`: every field is optional, and an empty string is always accepted.
 */
final class GiphyRules implements ModuleRules
{
    /**
     * `/^https?:\/\/.+/` with JavaScript's `.`, which excludes every line terminator.
     */
    private const URL = '/^https?:\/\/[^\n\r\x{2028}\x{2029}]/u';

    /**
     * {@inheritDoc}
     */
    public function check(array $module): void
    {
        if (self::isNonEmpty($module, 'apiKey') && Limits::presentAndNotStringUpTo($module, 'apiKey', 255)) {
            throw InvalidSettings::because('giphy.apiKey must be a string with max length 255');
        }
        if (array_key_exists('apiKeyCipher', $module) && !is_string($module['apiKeyCipher'])) {
            throw InvalidSettings::because('giphy.apiKeyCipher must be a string');
        }
        foreach (['searchUrl', 'trendingUrl'] as $key) {
            if (!self::isNonEmpty($module, $key)) {
                continue;
            }
            if (Limits::presentAndNotStringUpTo($module, $key, 500)) {
                throw InvalidSettings::because(sprintf('giphy.%s must be a string with max length 500', $key));
            }
            if (1 !== preg_match(self::URL, (string) $module[$key])) {
                throw InvalidSettings::because(sprintf('giphy.%s must be a valid HTTP/HTTPS URL', $key));
            }
        }
    }

    /**
     * `value !== undefined && value !== ''`.
     *
     * @param array<mixed> $module
     */
    private static function isNonEmpty(array $module, string $key): bool
    {
        return array_key_exists($key, $module) && '' !== $module[$key];
    }
}
