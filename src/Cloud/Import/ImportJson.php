<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use DateTimeImmutable;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

/**
 * Reads the values of a migration package's documents (specs/data-model.md §15.2): MongoDB Extended JSON v2,
 * canonical or relaxed, decoded by json_decode() into arrays. Every reader throws SkippedDocument with the field's
 * name when a value is not of its type, so the importer skips the document and reports why.
 */
final class ImportJson
{
    private const OID = '/^[0-9a-fA-F]{24}$/D';

    /**
     * Decodes one line of a `.jsonl` file into a document.
     *
     * @return array<string, mixed>
     * @throws SkippedDocument When the line is not a JSON object.
     */
    public static function document(string $line): array
    {
        $value = json_decode($line, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($value) || ([] !== $value && array_keys($value) === range(0, count($value) - 1))) {
            throw new SkippedDocument('', 'not a JSON object');
        }

        return $value;
    }

    /**
     * An ObjectId, lowercase.
     *
     * @throws SkippedDocument
     */
    public static function oid(mixed $value, string $field): string
    {
        $hex = is_array($value) && isset($value['$oid']) ? $value['$oid'] : $value;
        if (!is_string($hex) || 1 !== preg_match(self::OID, $hex)) {
            throw new SkippedDocument($field, 'not an ObjectId');
        }

        return strtolower($hex);
    }

    /**
     * An ObjectId, or null for null or a missing value.
     *
     * @throws SkippedDocument
     */
    public static function oidOrNull(mixed $value, string $field): ?string
    {
        return null === $value ? null : self::oid($value, $field);
    }

    /**
     * Milliseconds since the epoch of a date: `{"$date": {"$numberLong": "<ms>"}}`, `{"$date": "<ISO 8601>"}` or
     * `{"$date": <ms>}`.
     *
     * @throws SkippedDocument
     */
    public static function milliseconds(mixed $value, string $field): int
    {
        $date = is_array($value) && array_key_exists('$date', $value) ? $value['$date'] : null;
        if (is_array($date) && isset($date['$numberLong']) && is_string($date['$numberLong'])) {
            $date = $date['$numberLong'];
            if (1 === preg_match('/^-?\d{1,15}$/D', $date)) {
                return (int) $date;
            }
        } elseif (is_int($date)) {
            return $date;
        } elseif (is_string($date) && '' !== $date) {
            try {
                $parsed = new DateTimeImmutable($date);
            } catch (\Exception) {
                throw new SkippedDocument($field, 'not a date');
            }

            return (int) $parsed->format('Uv');
        }
        throw new SkippedDocument($field, 'not a date');
    }

    /**
     * A date as a `datetime(3)` column value (UTC).
     *
     * @throws SkippedDocument
     */
    public static function date(mixed $value, string $field): string
    {
        return SqlDateTime::fromMilliseconds(self::milliseconds($value, $field));
    }

    /**
     * A date, or null for null or a missing value.
     *
     * @throws SkippedDocument
     */
    public static function dateOrNull(mixed $value, string $field): ?string
    {
        return null === $value ? null : self::date($value, $field);
    }

    /**
     * A date, or the given default for a missing value.
     *
     * @throws SkippedDocument
     */
    public static function dateOr(mixed $value, string $field, string $default): string
    {
        return null === $value ? $default : self::date($value, $field);
    }

    /**
     * A number: a JSON number, `$numberInt`, `$numberLong`, `$numberDouble` or `$numberDecimal`.
     *
     * @throws SkippedDocument
     */
    public static function number(mixed $value, string $field): int|float
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_array($value) && 1 === count($value)) {
            $kind = (string) array_key_first($value);
            $text = $value[$kind];
            if (in_array($kind, ['$numberInt', '$numberLong', '$numberDouble', '$numberDecimal'], true)) {
                if (is_string($text) && is_numeric($text)) {
                    return 1 === preg_match('/^-?\d+$/D', $text) && strlen($text) < 19 ? (int) $text : (float) $text;
                }
                if (is_string($text) && in_array($text, ['NaN', 'Infinity', '-Infinity'], true)) {
                    throw new SkippedDocument($field, 'not a finite number');
                }
            }
        }
        throw new SkippedDocument($field, 'not a number');
    }

    /**
     * A counter: a whole number within the column's range, the default when missing; negative counts are 0.
     *
     * @throws SkippedDocument
     */
    public static function counter(mixed $value, string $field, int $default = 0): int
    {
        if (null === $value) {
            return $default;
        }
        $number = self::number($value, $field);

        return (int) max(0, min(2147483647, floor((float) $number)));
    }

    /**
     * A double, the default when missing.
     *
     * @throws SkippedDocument
     */
    public static function double(mixed $value, string $field, float $default = 0.0): float
    {
        return null === $value ? $default : (float) self::number($value, $field);
    }

    /**
     * A boolean, the default when missing.
     *
     * @throws SkippedDocument
     */
    public static function bool(mixed $value, string $field, bool $default): bool
    {
        if (null === $value) {
            return $default;
        }
        if (!is_bool($value)) {
            throw new SkippedDocument($field, 'not a boolean');
        }

        return $value;
    }

    /**
     * A string no longer than its column (`$max` characters; 0 for no limit).
     *
     * @throws SkippedDocument When it is not a string or is too long.
     */
    public static function text(mixed $value, string $field, int $max = 0): string
    {
        if (!is_string($value)) {
            throw new SkippedDocument($field, 'missing or not a string');
        }
        if ($max > 0 && mb_strlen($value, 'UTF-8') > $max) {
            throw new SkippedDocument($field, "longer than {$max} characters");
        }

        return $value;
    }

    /**
     * A string, or null for null or a missing value.
     *
     * @throws SkippedDocument
     */
    public static function textOrNull(mixed $value, string $field, int $max = 0): ?string
    {
        return null === $value ? null : self::text($value, $field, $max);
    }

    /**
     * One value of a closed list, or the default for a missing value.
     *
     * @param list<string> $allowed
     * @throws SkippedDocument When the value is not in the list.
     */
    public static function enum(mixed $value, string $field, array $allowed, ?string $default = null): string
    {
        if (null === $value && null !== $default) {
            return $default;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new SkippedDocument($field, 'a value outside ' . implode(', ', $allowed));
        }

        return $value;
    }

    /**
     * A value of a `Mixed` field (post `config`, `metadata`) with its Extended JSON wrappers removed: numbers as PHP
     * numbers, ObjectIds as their hex, dates as ISO 8601 strings.
     */
    public static function plain(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (1 === count($value)) {
            $kind = (string) array_key_first($value);
            $inner = $value[$kind];
            switch ($kind) {
                case '$oid':
                    return is_string($inner) ? strtolower($inner) : $inner;
                case '$numberInt':
                case '$numberLong':
                case '$numberDouble':
                case '$numberDecimal':
                    if (is_string($inner) && is_numeric($inner)) {
                        return 1 === preg_match('/^-?\d+$/D', $inner) && strlen($inner) < 19
                            ? (int) $inner
                            : (float) $inner;
                    }
                    return null;
                case '$date':
                    try {
                        $ms = self::milliseconds($value, '');
                    } catch (SkippedDocument) {
                        return null;
                    }
                    $seconds = (int) floor($ms / 1000);

                    return gmdate('Y-m-d\TH:i:s', $seconds) . sprintf('.%03dZ', $ms - $seconds * 1000);
            }
        }

        return array_map([self::class, 'plain'], $value);
    }
}
