<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Content;

use Quelora\Comments\Domain\Profiles\InterfaceLanguage;

/**
 * The translations the defaults of the first enable ship with (specs/gamification.md §3.12, §3.13, decision D138):
 * the seven level names and the currency's names in the widget's twelve languages. The base text stays what the
 * first enable writes today (the site language's gettext text, English without a language pack); the language that
 * base text is in gets no translation, so an administrator who renames a level or the currency sees the new name in
 * that language at once.
 *
 * The plugin seeds no quests and no shop items, so nothing else ships translated.
 */
final class DefaultTranslations
{
    /**
     * The default level names, lowest first: the English text (the base the plugin writes without a language pack)
     * and its translation in each language.
     *
     * @var list<array<string, string>>
     */
    public const LEVELS = [
        [
            'en' => 'Novice', 'ar' => 'مبتدئ', 'de' => 'Neuling', 'es' => 'Novato', 'fr' => 'Novice', 'he' => 'טירון',
            'hi' => 'नौसिखिया', 'it' => 'Novizio', 'ja' => '見習い', 'pt' => 'Novato', 'ru' => 'Новичок', 'zh' => '新手',
        ],
        [
            'en' => 'Seed', 'ar' => 'بذرة', 'de' => 'Keimling', 'es' => 'Semilla', 'fr' => 'Graine', 'he' => 'זרע',
            'hi' => 'बीज', 'it' => 'Seme', 'ja' => '種', 'pt' => 'Semente', 'ru' => 'Росток', 'zh' => '种子',
        ],
        [
            'en' => 'Thread Walker', 'ar' => 'جوّال النقاشات', 'de' => 'Fadenwanderer', 'es' => 'Caminante de hilos',
            'fr' => 'Arpenteur de fils', 'he' => 'מהלך השרשורים', 'hi' => 'चर्चा यात्री',
            'it' => 'Viandante dei thread', 'ja' => 'スレッドの旅人', 'pt' => 'Andarilho de conversas',
            'ru' => 'Странник обсуждений', 'zh' => '话题行者',
        ],
        [
            'en' => 'Signal Raiser', 'ar' => 'رافع الإشارة', 'de' => 'Signalgeber', 'es' => 'Emisor de señales',
            'fr' => 'Porteur de signaux', 'he' => 'מרים האותות', 'hi' => 'संकेत वाहक', 'it' => 'Portatore di segnali',
            'ja' => '発信者', 'pt' => 'Emissor de sinais', 'ru' => 'Сигнальщик', 'zh' => '信号传播者',
        ],
        [
            'en' => 'Master', 'ar' => 'أستاذ', 'de' => 'Meister', 'es' => 'Maestro', 'fr' => 'Maître', 'he' => 'אמן',
            'hi' => 'उस्ताद', 'it' => 'Maestro', 'ja' => '達人', 'pt' => 'Mestre', 'ru' => 'Мастер', 'zh' => '大师',
        ],
        [
            'en' => 'Lore Keeper', 'ar' => 'حارس المعرفة', 'de' => 'Wissenshüter', 'es' => 'Guardián del saber',
            'fr' => 'Gardien du savoir', 'he' => 'שומר הידע', 'hi' => 'ज्ञान रक्षक', 'it' => 'Custode del sapere',
            'ja' => '知識の守り手', 'pt' => 'Guardião do saber', 'ru' => 'Хранитель знаний', 'zh' => '知识守护者',
        ],
        [
            'en' => 'Oracle', 'ar' => 'العرّاف', 'de' => 'Orakel', 'es' => 'Oráculo', 'fr' => 'Oracle', 'he' => 'אורקל',
            'hi' => 'दैवज्ञ', 'it' => 'Oracolo', 'ja' => '預言者', 'pt' => 'Oráculo', 'ru' => 'Оракул', 'zh' => '先知',
        ],
    ];

    /**
     * The default currency's plural and singular names in each language.
     *
     * @var array<string, array{name: string, singularName: string}>
     */
    public const CURRENCY = [
        'en' => ['name' => 'Coins', 'singularName' => 'Coin'],
        'ar' => ['name' => 'عملات', 'singularName' => 'عملة'],
        'de' => ['name' => 'Münzen', 'singularName' => 'Münze'],
        'es' => ['name' => 'Monedas', 'singularName' => 'Moneda'],
        'fr' => ['name' => 'Pièces', 'singularName' => 'Pièce'],
        'he' => ['name' => 'מטבעות', 'singularName' => 'מטבע'],
        'hi' => ['name' => 'सिक्के', 'singularName' => 'सिक्का'],
        'it' => ['name' => 'Monete', 'singularName' => 'Moneta'],
        'ja' => ['name' => 'コイン', 'singularName' => 'コイン'],
        'pt' => ['name' => 'Moedas', 'singularName' => 'Moeda'],
        'ru' => ['name' => 'Монеты', 'singularName' => 'Монета'],
        'zh' => ['name' => '金币', 'singularName' => '金币'],
    ];

    /**
     * The translations of a default level's name, given the base name written: every language but the base's own
     * (English when the base is the English text, else the site's language, whose gettext text it is).
     *
     * @param int    $order        The level's place among the defaults (0 = the lowest).
     * @param string $base         The name written as the base text.
     * @param string $siteLanguage The site's widget language (InterfaceLanguage::forLocale()).
     * @return array<string, array<string, string>> Translations of the `level` kind; empty for an unknown order.
     */
    public static function level(int $order, string $base, string $siteLanguage): array
    {
        $names = self::LEVELS[$order] ?? null;
        if (null === $names) {
            return [];
        }
        $skip = $base === $names['en'] ? 'en' : $siteLanguage;
        $translations = [];
        foreach ($names as $language => $name) {
            if ($language !== $skip) {
                $translations[$language] = ['name' => $name];
            }
        }

        return self::ordered($translations);
    }

    /**
     * The translations of the default currency, given the plural name written as the base: every language but the
     * base's own (as level()).
     *
     * @return array<string, array<string, string>> Translations of the `currency` kind.
     */
    public static function currency(string $base, string $siteLanguage): array
    {
        $skip = $base === self::CURRENCY['en']['name'] ? 'en' : $siteLanguage;
        $translations = [];
        foreach (self::CURRENCY as $language => $names) {
            if ($language !== $skip) {
                $translations[$language] = $names;
            }
        }

        return self::ordered($translations);
    }

    /**
     * Translations in the widget's language order, as ContentTranslations::clean() writes them.
     *
     * @param array<string, array<string, string>> $translations
     * @return array<string, array<string, string>>
     */
    private static function ordered(array $translations): array
    {
        $ordered = [];
        foreach (InterfaceLanguage::SHIPPED as $language) {
            if (isset($translations[$language])) {
                $ordered[$language] = $translations[$language];
            }
        }

        return $ordered;
    }
}
