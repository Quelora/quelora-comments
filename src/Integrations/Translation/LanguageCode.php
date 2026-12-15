<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Translation;

/**
 * Two-letter language codes, as comments store them and as translations are asked for (specs/services.md §7, §22).
 */
final class LanguageCode
{
    /** What a comment stores when detection failed: the original's `'unknown'` cut to two letters. */
    public const UNKNOWN = 'un';

    /**
     * The two-letter language of a locale or language tag (`es`, `es_AR`, `pt-BR`, `ZH`); null when its language
     * subtag is not two letters (`fil`, `""`), since cutting a three-letter code to two names another language.
     */
    public static function target(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }
        $language = strtolower(explode('_', str_replace('-', '_', trim($value)), 2)[0]);

        return 1 === preg_match('/^[a-z]{2}$/', $language) ? $language : null;
    }

    /**
     * The code a comment stores for a provider's answer: its first two letters, lowercase, as the original's
     * `substr(lang, 0, 2)` (`zh-Tw` → `zh`, Google's undetermined `und` → `un`); UNKNOWN for anything that is not a
     * language code.
     */
    public static function detected(string $value): string
    {
        $language = strtolower(substr(trim($value), 0, 2));

        return 1 === preg_match('/^[a-z]{2}$/', $language) ? $language : self::UNKNOWN;
    }
}
