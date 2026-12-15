<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Extensions\Gamification;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\Gamification\Content\ContentTranslations;
use Quelora\Comments\Extensions\Gamification\Content\DefaultTranslations;
use Quelora\Comments\Extensions\Gamification\Defaults;

/**
 * The translations the default levels and currency ship with (specs/gamification.md §3.12, decision D138).
 */
final class DefaultTranslationsTest extends TestCase
{
    public function testEveryDefaultIsTranslatedIntoEveryLanguageWithinItsField(): void
    {
        $this->assertCount(count(Defaults::LEVEL_POINTS), DefaultTranslations::LEVELS);
        $languages = InterfaceLanguage::SHIPPED;
        sort($languages);
        foreach (DefaultTranslations::LEVELS as $order => $names) {
            $shipped = array_keys($names);
            sort($shipped);
            $this->assertSame($languages, $shipped, 'Level ' . $order);
            $all = array_map(static fn (string $name): array => ['name' => $name], $names);
            $this->assertSame(
                count($languages),
                count(ContentTranslations::clean(ContentTranslations::LEVEL, $all) ?? []),
                'Level ' . $order . ': every name is a valid translation.'
            );
        }
        $shipped = array_keys(DefaultTranslations::CURRENCY);
        sort($shipped);
        $this->assertSame($languages, $shipped);
        $this->assertSame(
            count($languages),
            count(ContentTranslations::clean(ContentTranslations::CURRENCY, DefaultTranslations::CURRENCY) ?? [])
        );
        $this->assertSame(['name' => 'Coins', 'singularName' => 'Coin'], DefaultTranslations::CURRENCY['en']);
        $this->assertSame(
            ['Novice', 'Seed', 'Thread Walker', 'Signal Raiser', 'Master', 'Lore Keeper', 'Oracle'],
            array_column(DefaultTranslations::LEVELS, 'en')
        );
    }

    public function testTheBaseTextsOwnLanguageGetsNoTranslation(): void
    {
        $english = DefaultTranslations::level(1, 'Seed', 'fr');
        $this->assertArrayNotHasKey('en', $english, 'The English base on a French site without its language pack.');
        $this->assertSame(['name' => 'Semilla'], $english['es']);
        $this->assertSame(['name' => 'Graine'], $english['fr'], 'The site language: the base is not in it.');
        $this->assertCount(11, $english);
        $this->assertSame(array_values(array_diff(InterfaceLanguage::SHIPPED, ['en'])), array_keys($english));

        $spanish = DefaultTranslations::level(1, 'Semilla', 'es');
        $this->assertArrayNotHasKey('es', $spanish, 'A base in the site language.');
        $this->assertSame(['name' => 'Seed'], $spanish['en']);

        $this->assertSame([], DefaultTranslations::level(7, 'Level 8', 'en'));

        $currency = DefaultTranslations::currency('Coins', 'de');
        $this->assertArrayNotHasKey('en', $currency);
        $this->assertSame(['name' => 'Münzen', 'singularName' => 'Münze'], $currency['de']);
        $this->assertArrayNotHasKey('de', DefaultTranslations::currency('Münzen', 'de'));
    }
}
