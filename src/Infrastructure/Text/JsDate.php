<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Text;

use DateTimeImmutable;
use Exception;

/**
 * Approximation of JavaScript's `!isNaN(Date.parse(value))`, used where the original accepts a configuration date
 * only when V8 can parse it (specs/data-model.md §10.2).
 *
 * V8's parser is lenient and undocumented; this accepts the two families the original data actually holds: ISO 8601
 * (what the dashboard writes) and RFC 2822 (what `Date.prototype.toUTCString()` and e-mail headers write).
 */
final class JsDate
{
    /**
     * ISO 8601 as V8 accepts it: date, optional time with optional seconds and fraction, optional zone.
     */
    private const ISO = '/^(\d{4})-(\d{2})-(\d{2})'
        . '(?:T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

    /**
     * RFC 2822 layouts, with and without the weekday and the seconds; `T` accepts both `+0200` and `GMT`.
     */
    private const RFC2822 = ['D, d M Y H:i:s T', 'd M Y H:i:s T', 'D, d M Y H:i T', 'd M Y H:i T'];

    /**
     * Whether `Date.parse($value)` would return a number rather than NaN.
     */
    public static function parses(string $value): bool
    {
        if (1 === preg_match(self::ISO, $value, $parts)) {
            return self::isoFieldsInRange($parts) && self::constructs($value);
        }

        foreach (self::RFC2822 as $format) {
            if (false !== DateTimeImmutable::createFromFormat($format, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * V8 rejects out-of-range fields that PHP would roll over (month 13, day 0, second 60), but it accepts any day up
     * to 31 whatever the month, and the hour 24 when nothing follows it.
     *
     * @param array<int, string> $parts Matches of self::ISO.
     */
    private static function isoFieldsInRange(array $parts): bool
    {
        $month = (int) $parts[2];
        $day = (int) $parts[3];
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return false;
        }
        if (!isset($parts[4]) || '' === $parts[4]) {
            return true;
        }

        $hour = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = isset($parts[6]) && '' !== $parts[6] ? (int) $parts[6] : 0;
        if ($minute > 59 || $second > 59 || $hour > 24) {
            return false;
        }

        return $hour < 24 || (0 === $minute && 0 === $second);
    }

    /**
     * Whether PHP's own parser accepts the value, as the spec's approximation requires.
     */
    private static function constructs(string $value): bool
    {
        try {
            new DateTimeImmutable($value);
        } catch (Exception $e) {
            return false;
        }

        return true;
    }
}
