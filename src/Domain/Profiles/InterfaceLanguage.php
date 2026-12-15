<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

/**
 * The interface language a new profile starts with, `settings.interface.defaultLanguage` (decision D74): the site
 * locale's language when the widget ships a translation for it, otherwise English.
 *
 * The widget applies the stored language on every session, so the original default, Spanish, gave every member of
 * an English site a Spanish interface; a language without a translation would show untranslated keys.
 */
final class InterfaceLanguage
{
    /**
     * The languages of the vendored widget build (`widget/locales/`). A unit test keeps the list in step with the
     * build.
     *
     * @var list<string>
     */
    public const SHIPPED = ['ar', 'de', 'en', 'es', 'fr', 'he', 'hi', 'it', 'ja', 'pt', 'ru', 'zh'];

    /**
     * The language of sites whose language the widget does not ship.
     */
    public const FALLBACK = 'en';

    /**
     * The interface language for a WordPress locale such as `pt_BR` or `de_DE_formal`: its language subtag when
     * shipped. The whole subtag is compared, so a three-letter language (`arg`, Aragonese) is not taken for a
     * two-letter one (`ar`, Arabic).
     */
    public static function forLocale(string $locale): string
    {
        $language = strtolower(explode('_', str_replace('-', '_', $locale), 2)[0]);

        return in_array($language, self::SHIPPED, true) ? $language : self::FALLBACK;
    }
}
