<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings\Site\Rules;

use Quelora\Comments\Infrastructure\Settings\InvalidSettings;
use Quelora\Comments\Infrastructure\Settings\JsValue;

/**
 * Checks several module rules share, written as the original writes them.
 */
final class Limits
{
    /**
     * `value && value.length > max`: true only for a truthy value whose length (UTF-16 units for strings, item count
     * for arrays) exceeds $max. A number or a boolean has no length and passes, as in the original.
     */
    public static function longerThan(mixed $value, int $max): bool
    {
        if (!JsValue::truthy($value)) {
            return false;
        }
        $length = JsValue::length($value);

        return null !== $length && $length > $max;
    }

    /**
     * `value !== undefined && (typeof value !== 'string' || value.length > max)`.
     *
     * @param array<mixed> $module
     */
    public static function presentAndNotStringUpTo(array $module, string $key, int $max): bool
    {
        if (!array_key_exists($key, $module)) {
            return false;
        }
        $value = $module[$key];

        return !is_string($value) || JsValue::length($value) > $max;
    }

    /**
     * `if (configJson && typeof configJson !== 'object') throw …` (JS `typeof` is also 'object' for arrays).
     *
     * @param array<mixed> $module
     *
     * @throws InvalidSettings
     */
    public static function checkConfigJson(array $module): void
    {
        $value = $module['configJson'] ?? null;
        if (JsValue::truthy($value) && !is_array($value)) {
            throw InvalidSettings::because('configJson must be an object');
        }
    }
}
