<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Moderation;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Moderation\BannedWords;

/**
 * Covers the banned words match (decision D22): whole words, any case, accents ignored.
 */
final class BannedWordsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function cases(): iterable
    {
        yield 'a whole word' => ['Esto es spam puro', ['spam'], true];
        yield 'any case' => ['Esto es SPAM', ['Spam'], true];
        yield 'accents ignored both ways' => ['Qué café', ['cafe'], true];
        yield 'accented list entry' => ['que cafe', ['café'], true];
        yield 'inside a longer word does not count' => ['spammer', ['spam'], false];
        yield 'punctuation is a boundary' => ['¡spam!', ['spam'], true];
        yield 'a phrase' => ['compra ya mismo', ['compra ya'], true];
        yield 'empty entries are ignored' => ['nada', ['', '  '], false];
        yield 'no words' => ['spam', [], false];
        yield 'the second list counts' => ['oferta', ['spam', 'oferta'], true];
    }

    /**
     * @dataProvider cases
     * @param list<string> $words
     */
    public function testMatchesWholeWords(string $text, array $words, bool $expected): void
    {
        $filter = new BannedWords(static fn (string $text): string => strtr($text, ['é' => 'e', 'É' => 'E']));

        self::assertSame($expected, $filter->found($text, $words));
    }
}
