<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Profiles;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;

/**
 * Covers the interface language of new profiles (decision D74).
 */
final class InterfaceLanguageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'English' => ['en_US', 'en'];
        yield 'a regional variant' => ['pt_BR', 'pt'];
        yield 'a formal variant' => ['de_DE_formal', 'de'];
        yield 'a language without a region' => ['ja', 'ja'];
        yield 'Hebrew' => ['he_IL', 'he'];
        yield 'Chinese' => ['zh_TW', 'zh'];
        yield 'a BCP 47 tag' => ['es-AR', 'es'];
        yield 'a language the widget does not ship' => ['nl_NL', 'en'];
        yield 'a three-letter language is not a two-letter one' => ['arg', 'en'];
        yield 'an empty locale' => ['', 'en'];
    }

    /**
     * @dataProvider locales
     */
    public function testTheSiteLocaleGivesTheLanguage(string $locale, string $expected): void
    {
        self::assertSame($expected, InterfaceLanguage::forLocale($locale));
    }

    public function testTheListMatchesTheVendoredWidgetLocales(): void
    {
        $directories = glob(dirname(__DIR__, 4) . '/widget/locales/*', GLOB_ONLYDIR);
        self::assertNotFalse($directories);
        $shipped = array_map('basename', $directories);
        sort($shipped);

        self::assertSame($shipped, InterfaceLanguage::SHIPPED);
    }
}
