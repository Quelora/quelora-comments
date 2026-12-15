<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\Giphy;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Integrations\Giphy\GifQuery;

/**
 * The query parameters of the GIF routes read as the original read them (`giphyController.js`).
 */
final class GifQueryTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function texts(): iterable
    {
        yield 'missing' => [null, ''];
        yield 'empty' => ['', ''];
        yield 'blank' => ["  \u{00A0}\t", ''];
        yield 'trimmed and lowercased' => ['  Happy CAT ', 'happy cat'];
        yield 'accented capitals' => ['ÉLAN', 'élan'];
        yield 'repeated key' => [['Cat', 'Dog'], 'cat,dog'];
        yield 'cut at 100' => [str_repeat('a', 150), str_repeat('a', 100)];
        yield 'astral characters count twice' => [str_repeat('😀', 60), str_repeat('😀', 50)];
        yield 'a split pair is left out' => ['a' . str_repeat('😀', 60), 'a' . str_repeat('😀', 49)];
    }

    /**
     * @dataProvider texts
     */
    public function testTheSearchText(mixed $raw, string $text): void
    {
        $this->assertSame($text, GifQuery::text($raw));
    }

    /**
     * @return iterable<string, array{mixed, int|null}>
     */
    public static function offsets(): iterable
    {
        yield 'missing' => [null, 0];
        yield 'zero' => ['0', 0];
        yield 'forty' => ['40', 40];
        yield 'eighty' => ['80', 80];
        yield 'trailing text' => ['40abc', 40];
        yield 'leading spaces' => [' 80', 80];
        yield 'plus sign' => ['+40', 40];
        yield 'negative zero' => ['-0', 0];
        yield 'leading zeros' => ['00000000000040', 40];
        yield 'first of a list' => [['40', '80'], 40];
        yield 'empty' => ['', null];
        yield 'text' => ['abc', null];
        yield 'not a page start' => ['10', null];
        yield 'past the last page' => ['120', null];
        yield 'negative' => ['-40', null];
        yield 'hexadecimal' => ['0' . 'x28', 0];
        yield 'huge' => ['99999999999999999999', null];
    }

    /**
     * @dataProvider offsets
     */
    public function testTheOffset(mixed $raw, ?int $offset): void
    {
        $this->assertSame($offset, GifQuery::offset($raw));
    }

    public function testTheAllowedOffsetsAreThreePages(): void
    {
        $this->assertSame([0, 40, 80], GifQuery::allowedOffsets());
    }
}
