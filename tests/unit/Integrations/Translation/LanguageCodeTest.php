<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Translation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Translation\LanguageCode;

/**
 * Two-letter codes: the target of a translation (specs/services.md §22, "Normalize the target to 2 letters") and the
 * language a comment stores after detection (§7).
 */
final class LanguageCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function targets(): iterable
    {
        yield 'a code' => ['es', 'es'];
        yield 'a WordPress locale' => ['es_AR', 'es'];
        yield 'a formal locale' => ['de_DE_formal', 'de'];
        yield 'a language tag' => ['pt-BR', 'pt'];
        yield 'upper case' => ['ZH', 'zh'];
        yield 'spaces' => [' fr ', 'fr'];
        yield 'a three-letter language' => ['fil', null];
        yield 'a three-letter locale' => ['arg_ES', null];
        yield 'empty' => ['', null];
        yield 'missing' => [null, null];
        yield 'not letters' => ['1a', null];
    }

    /**
     * @dataProvider targets
     */
    public function testATargetIsTheLanguageSubtagWhenItHasTwoLetters(?string $value, ?string $expected): void
    {
        $this->assertSame($expected, LanguageCode::target($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function detections(): iterable
    {
        yield 'a code' => ['en', 'en'];
        yield 'a region' => ['zh-Tw', 'zh'];
        yield 'a script' => ['zh-Hant', 'zh'];
        yield 'upper case' => ['FR', 'fr'];
        yield 'undetermined' => ['und', 'un'];
        yield 'the original unknown' => ['unknown', 'un'];
        yield 'empty' => ['', 'un'];
        yield 'one letter' => ['e', 'un'];
        yield 'not letters' => ['1a', 'un'];
    }

    /**
     * @dataProvider detections
     */
    public function testADetectionKeepsTwoLetters(string $value, string $expected): void
    {
        $this->assertSame($expected, LanguageCode::detected($value));
    }
}
