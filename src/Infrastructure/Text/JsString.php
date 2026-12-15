<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Text;

/**
 * String semantics of the original JavaScript code, which the port must reproduce where a value or a length decides
 * whether input is accepted (specs/data-model.md §1.3).
 */
final class JsString
{
    /**
     * `String.prototype.length`: UTF-16 code units, not bytes and not code points.
     *
     * Characters outside the Basic Multilingual Plane count twice (a surrogate pair). Invalid UTF-8, which JSON input
     * cannot carry, is measured in bytes so that the result is never smaller than the stored size.
     */
    public static function length(string $value): int
    {
        $characters = preg_match_all('/./us', $value);
        $astral = preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $value);
        if (false === $characters || false === $astral) {
            return strlen($value);
        }

        return $characters + $astral;
    }

    /**
     * `String.prototype.trim()`, which the Mongoose `trim` setter runs: Unicode whitespace, line terminators and
     * U+FEFF at both ends (specs/data-model.md §1.3). PHP's trim() only knows ASCII whitespace.
     */
    public static function trim(string $value): string
    {
        $trimmed = preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $value);

        // Invalid UTF-8 makes the pattern fail; such a value cannot come from WordPress, so it is kept as given.
        return null === $trimmed ? $value : $trimmed;
    }

    /**
     * JavaScript's `String(value)` (and template-literal interpolation) for the values a JSON body can carry.
     */
    public static function of(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (null === $value) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (floor($value) === $value && abs($value) < 1e21) {
                return sprintf('%.0f', $value);
            }

            // Shortest round-trip form; JS writes 1e+21 where PHP writes 1.0E+21. (JS also switches to exponent
            // notation only below 1e-6, a difference no settings value is expected to reach.)
            return strtolower(str_replace('.0E', 'E', var_export($value, true)));
        }
        if (is_array($value)) {
            if (array_keys($value) !== range(0, count($value) - 1) && [] !== $value) {
                return '[object Object]';
            }

            // Array.prototype.toString(): elements joined by commas, null and undefined as empty strings.
            return implode(',', array_map(
                static fn (mixed $item): string => null === $item ? '' : self::of($item),
                $value
            ));
        }

        return '[object Object]';
    }
}
