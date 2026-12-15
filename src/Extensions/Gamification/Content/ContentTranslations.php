<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Content;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use Quelora\Comments\Infrastructure\Text\JsString;
use stdClass;

/**
 * The per-language versions of the texts an administrator writes for members (specs/gamification.md §3.13, decision
 * D138): a level's name and description, a quest's title and description, a shop item's name and description, and
 * the currency's names. Each text keeps its base value, the one the cloud has; its translations sit next to it as
 * `{"<language>": {"<field>": "<text>"}}`, for the widget's languages only (InterfaceLanguage::SHIPPED), every text
 * within its base field's length. A member reads the text in their language when it has one, the base text
 * otherwise; nothing is translated when a member reads it.
 *
 * Stored as JSON in the `translations` column of levels, quests and shop items (NULL when there is none) and as
 * `currency.translations` in the settings.
 *
 * @phpstan-type Translations array<string, array<string, string>>
 */
final class ContentTranslations
{
    public const LEVEL = 'level';
    public const QUEST = 'quest';
    public const ITEM = 'item';
    public const CURRENCY = 'currency';

    /**
     * The translatable fields of each kind, with the longest text each holds (UTF-16 units, as the base field).
     */
    public const FIELDS = [
        self::LEVEL => ['name' => 64, 'description' => 500],
        self::QUEST => ['title' => 100, 'description' => 500],
        self::ITEM => ['name' => 191, 'description' => 1000],
        self::CURRENCY => ['name' => 32, 'singularName' => 32],
    ];

    /**
     * The translations an administrator sent, normalized: languages in the widget's order, fields in the kind's
     * order, texts trimmed, empty texts and languages left out. Null when the value is not acceptable: not an
     * object, a language the widget does not ship, a field the kind does not translate, a text that is not a string
     * or is longer than its field.
     *
     * @return Translations|null
     */
    public static function clean(string $kind, mixed $value): ?array
    {
        $fields = self::FIELDS[$kind] ?? null;
        $value = self::members($value);
        if (null === $fields || null === $value) {
            return null;
        }
        foreach (array_keys($value) as $language) {
            if (!in_array((string) $language, InterfaceLanguage::SHIPPED, true)) {
                return null;
            }
        }
        $clean = [];
        foreach (InterfaceLanguage::SHIPPED as $language) {
            if (null === ($value[$language] ?? null)) {
                continue;
            }
            $texts = self::members($value[$language]);
            if (null === $texts) {
                return null;
            }
            foreach (array_keys($texts) as $field) {
                if (!isset($fields[(string) $field])) {
                    return null;
                }
            }
            foreach ($fields as $field => $max) {
                $text = $texts[$field] ?? null;
                if (null === $text) {
                    continue;
                }
                if (!is_string($text)) {
                    return null;
                }
                $text = trim($text);
                if (JsString::length($text) > $max) {
                    return null;
                }
                if ('' !== $text) {
                    $clean[$language][$field] = $text;
                }
            }
        }

        return $clean;
    }

    /**
     * Stored translations (a column's JSON text, or the decoded settings), keeping only what clean() would accept
     * entry by entry: what is not acceptable is left out instead of refusing the whole value.
     *
     * @return Translations
     */
    public static function read(string $kind, mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = '' === $stored ? null : json_decode($stored, true);
        }
        $fields = self::FIELDS[$kind] ?? [];
        if (!is_array($stored)) {
            return [];
        }
        $read = [];
        foreach (InterfaceLanguage::SHIPPED as $language) {
            $texts = $stored[$language] ?? null;
            if (!is_array($texts)) {
                continue;
            }
            foreach ($fields as $field => $max) {
                $text = $texts[$field] ?? null;
                if (is_string($text) && '' !== trim($text) && JsString::length(trim($text)) <= $max) {
                    $read[$language][$field] = trim($text);
                }
            }
        }

        return $read;
    }

    /**
     * The column value of translations: JSON, or null when there is none.
     *
     * @param Translations $translations
     */
    public static function encode(array $translations): ?string
    {
        return [] === $translations
            ? null
            : (string) wp_json_encode($translations, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Translations as a JSON object for an answer or a document (`{}` when there is none).
     *
     * @param Translations $translations
     */
    public static function object(array $translations): stdClass
    {
        $object = new stdClass();
        foreach ($translations as $language => $texts) {
            $object->{$language} = (object) $texts;
        }

        return $object;
    }

    /**
     * The text a reader of a language sees: its translation, else the base text. A null language reads the base.
     *
     * @param Translations $translations
     */
    public static function text(array $translations, ?string $language, string $field, ?string $base): ?string
    {
        if (null === $language) {
            return $base;
        }

        return $translations[$language][$field] ?? $base;
    }

    /**
     * A document with its translatable fields in a reader's language: each field the language translates replaces
     * the base text, or is added when the base has none (a description); the others stay as they are.
     *
     * @param array<string, mixed> $document
     * @param Translations         $translations
     * @return array<string, mixed>
     */
    public static function localize(string $kind, array $document, array $translations, ?string $language): array
    {
        if (null === $language || !isset($translations[$language])) {
            return $document;
        }
        foreach (array_keys(self::FIELDS[$kind] ?? []) as $field) {
            $text = $translations[$language][$field] ?? null;
            if (null !== $text) {
                $document[$field] = $text;
            }
        }

        return $document;
    }

    /**
     * The members of a decoded JSON object by name; null when the value is not an object (an empty array is `{}` or
     * `[]`, both read as an empty object).
     *
     * @return array<string, mixed>|null
     */
    private static function members(mixed $value): ?array
    {
        if (!is_array($value) || ([] !== $value && JsValue::isList($value))) {
            return null;
        }
        $members = [];
        foreach ($value as $name => $member) {
            $members[(string) $name] = $member;
        }

        return $members;
    }
}
