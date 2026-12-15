<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Settings;

use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * JavaScript type tests of the original validators, applied to values decoded from JSON into PHP.
 *
 * Objects arrive as associative arrays, so an empty PHP array may have been `{}` or `[]`: it passes both
 * isObject() and isArray(). Every rule that depends on the difference accepts both, which is the lenient reading.
 */
final class JsValue
{
    /**
     * JavaScript truthiness: everything except false, 0, -0, NaN, `""`, null and undefined. Arrays and objects,
     * even empty ones, are truthy, and so is the string `"0"`.
     */
    public static function truthy(mixed $value): bool
    {
        return !(null === $value || false === $value || '' === $value || 0 === $value || 0.0 === $value);
    }

    /**
     * `typeof value === 'number'`; JSON cannot carry NaN or Infinity.
     */
    public static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    /**
     * `Array.isArray(value)`.
     */
    public static function isArray(mixed $value): bool
    {
        return is_array($value) && self::isList($value);
    }

    /**
     * `typeof value === 'object' && value !== null && !Array.isArray(value)`.
     */
    public static function isObject(mixed $value): bool
    {
        return is_array($value) && ([] === $value || !self::isList($value));
    }

    /**
     * `value.length` as the original reads it on unchecked input: UTF-16 units for strings, the item count for
     * arrays, undefined (null) for anything else.
     */
    public static function length(mixed $value): ?int
    {
        if (is_string($value)) {
            return JsString::length($value);
        }
        if (self::isArray($value)) {
            return count($value);
        }

        return null;
    }

    /**
     * Whether the keys are 0, 1, 2, … in order (`array_is_list()`, which needs PHP 8.1).
     *
     * @param array<mixed> $value
     */
    public static function isList(array $value): bool
    {
        $expected = 0;
        foreach (array_keys($value) as $key) {
            if ($key !== $expected) {
                return false;
            }
            ++$expected;
        }

        return true;
    }
}
