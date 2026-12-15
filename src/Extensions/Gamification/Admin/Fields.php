<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsString;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages go out as JSON, never as HTML.

/**
 * Reads the whitelisted fields of an admin body (specs/gamification.md §6.1): each reader takes a field's value as
 * JSON decoded it and answers the value to store, or throws Invalid with the route's text. A field the body leaves
 * out is not read at all; unknown fields are never looked at. The cloud passed bodies to Mongo as they were (G19).
 */
final class Fields
{
    /**
     * A whole number within bounds: a JSON integer, a float without a fraction or a decimal string (forms send
     * text).
     *
     * @throws Invalid
     */
    public static function integer(mixed $value, int $min, int $max, string $message): int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 53) {
            $value = (int) $value;
        } elseif (is_string($value) && 1 === preg_match('/^-?\d{1,18}$/D', trim($value))) {
            $value = (int) trim($value);
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new Invalid($message);
        }

        return $value;
    }

    /**
     * A finite number (stored-only fields such as `reputation`).
     *
     * @throws Invalid
     */
    public static function number(mixed $value, string $message): float
    {
        if (is_string($value) && is_numeric(trim($value))) {
            $value = (float) trim($value);
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            throw new Invalid($message);
        }

        return (float) $value;
    }

    /**
     * A boolean: JSON `true` or `false` (also `1`, `0`, `"true"`, `"false"`, as forms send them).
     *
     * @throws Invalid
     */
    public static function boolean(mixed $value, string $message): bool
    {
        return match (true) {
            is_bool($value) => $value,
            1 === $value, '1' === $value, 'true' === $value => true,
            0 === $value, '0' === $value, 'false' === $value => false,
            default => throw new Invalid($message),
        };
    }

    /**
     * A text of `$min` to `$max` UTF-16 units once trimmed (the cloud's lengths count JavaScript characters).
     *
     * @throws Invalid
     */
    public static function text(mixed $value, int $min, int $max, string $message): string
    {
        if (!is_string($value)) {
            throw new Invalid($message);
        }
        $value = trim($value);
        $length = JsString::length($value);
        if ($length < $min || $length > $max) {
            throw new Invalid($message);
        }

        return $value;
    }

    /**
     * An optional text: null, absent or empty is null; anything else must hold at most `$max` units.
     *
     * @throws Invalid
     */
    public static function optionalText(mixed $value, int $max, string $message): ?string
    {
        if (null === $value || (is_string($value) && '' === trim($value))) {
            return null;
        }

        return self::text($value, 1, $max, $message);
    }

    /**
     * One of the allowed values.
     *
     * @param list<string> $allowed
     * @throws Invalid
     */
    public static function oneOf(mixed $value, array $allowed, string $message): string
    {
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new Invalid($message);
        }

        return $value;
    }

    /**
     * A JSON object, as its fields (`{}` is an empty list once decoded).
     *
     * @return array<string, mixed>
     * @throws Invalid
     */
    public static function object(mixed $value, string $message): array
    {
        if (!is_array($value) || ([] !== $value && JsValue::isList($value))) {
            throw new Invalid($message);
        }
        $fields = [];
        foreach ($value as $name => $field) {
            $fields[(string) $name] = $field;
        }

        return $fields;
    }

    /**
     * A JSON object stored as text (`perks`, `metadataFilter`).
     *
     * @throws Invalid
     */
    public static function json(mixed $value, string $message): string
    {
        $fields = self::object($value, $message);

        return [] === $fields ? '{}' : (string) wp_json_encode($fields);
    }

    /**
     * An optional instant: null or empty is null; otherwise a date JavaScript parses, in stored form.
     *
     * @throws Invalid
     */
    public static function date(mixed $value, string $message): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $date = ApiDate::toSql($value);
        if (null === $date) {
            throw new Invalid($message);
        }

        return $date;
    }

    /**
     * The `translations` of a level, quest, shop item or the currency (specs/gamification.md §3.13): an object of the
     * widget's languages, each an object of the kind's translatable fields, each text within its base field's
     * length. Empty texts and languages are dropped.
     *
     * @return array<string, array<string, string>>
     * @throws Invalid `Invalid translations`.
     */
    public static function translations(string $kind, mixed $value): array
    {
        $translations = ContentTranslations::clean($kind, $value);
        if (null === $translations) {
            throw new Invalid('Invalid translations');
        }

        return $translations;
    }

    /**
     * The `translations` column of a body's translations (NULL when there is none).
     *
     * @throws Invalid `Invalid translations`.
     */
    public static function translationsColumn(string $kind, mixed $value): ?string
    {
        return ContentTranslations::encode(self::translations($kind, $value));
    }
}
