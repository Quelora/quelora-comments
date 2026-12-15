<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Content;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Integrations\Translation\LanguageCode;

/**
 * The language a member reads gamification texts in (specs/gamification.md §5.1, decision D138): the language their
 * widget shows, which the widget keeps in the profile's `settings.interface.defaultLanguage` (it applies the stored
 * value on every session and stores the member's choice when they change it), as comment translation reads it
 * (decision D74, `Api\Public\Comments\ReaderLanguage`); then the profile's `locale`; then the language a new profile
 * would get, the site's. Always one of the widget's languages, so a stored value such as `auto` or `es_AR` still
 * names one.
 */
final class ReaderLanguage
{
    /**
     * The reader's two-letter language.
     *
     * @param string|null $setting The profile's `settings.interface.defaultLanguage`.
     * @param string|null $locale  The profile's `locale`.
     * @param string      $site    The site's widget language (InterfaceLanguage::forLocale(get_locale())).
     */
    public static function pick(?string $setting, ?string $locale, string $site): string
    {
        foreach ([$setting, $locale, $site] as $candidate) {
            $language = LanguageCode::target($candidate);
            if (null !== $language && in_array($language, InterfaceLanguage::SHIPPED, true)) {
                return $language;
            }
        }

        return InterfaceLanguage::FALLBACK;
    }
}
