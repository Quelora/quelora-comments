<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Comments;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\TextCleaner;

/**
 * Covers the text a comment stores (specs/data-model.md §5.3, decision D21).
 */
final class TextCleanerTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function texts(): iterable
    {
        yield 'trimmed' => ["  Hola mundo \n", 'Hola mundo'];
        yield 'tags removed' => ['<b>Hola</b> <i>mundo</i>', 'Hola mundo'];
        yield 'a less-than sign in plain text stays (D21)' => ['a < b y b > c', 'a < b y b > c'];
        yield 'emoji with joiners and selectors stay' => ["👩\u{200D}💻 ❤\u{FE0F}", "👩\u{200D}💻 ❤\u{FE0F}"];
        yield 'control and combining characters go' => ["a\u{0007}b\u{0301}c", 'abc'];
        yield 'accented letters stay' => ['ñandú café', 'ñandú café'];
        yield 'blank' => ['   ', ''];
        yield 'only tags' => ['<p></p>', ''];
        yield 'not text' => [42, ''];
        yield 'null' => [null, ''];
        // D133 item 8 (finding R13): code is kept as written, tags outside it still go.
        yield 'a fenced block keeps its code' => [
            "Look:\n```js\nif (a<b && c>d) {}\nList<String> x;\nx << 2; y >> 1\n```\n<b>done</b>",
            "Look:\n```js\nif (a<b && c>d) {}\nList<String> x;\nx << 2; y >> 1\n```\ndone",
        ];
        yield 'a code span keeps its code' => [
            'Use `List<String>` and `if (a<b && c>d) {}`, not <b>bold</b>.',
            'Use `List<String>` and `if (a<b && c>d) {}`, not bold.',
        ];
        yield 'a double-backtick span with a backtick inside' => ['x ``a<b>`c`` <i>y</i>', 'x ``a<b>`c`` y'];
        yield 'an unclosed backtick is text' => ['a ` <b>b</b>', 'a ` b'];
        yield 'an unclosed fence runs to the end' => ["<b>x</b>\n~~~\n<b>kept</b>", "x\n~~~\n<b>kept</b>"];
        yield 'an indented fence with blank lines and indentation' => [
            "  ```py\n    if a<b:\n\n        pass\n  ```",
            "```py\n    if a<b:\n\n        pass\n  ```",
        ];
        yield 'white space around code is kept' => ['<i>a</i> `x<y>` <i>b</i>', 'a `x<y>` b'];
        yield 'script contents outside code still go' => ["`a<b>`\n<script>alert(1)</script>tail", "`a<b>`\ntail"];
        yield 'the character filter applies inside code' => ["```\na\u{0007}b\n```", "```\nab\n```"];
        yield 'a quoted fence is not code' => ["> ```\n> <b>x</b>", "> ```\n> x"];
    }

    /**
     * @dataProvider texts
     */
    public function testCleansAsTheOriginalDid(mixed $text, string $expected): void
    {
        self::assertSame($expected, $this->cleaner()->clean($text));
    }

    /**
     * A cleaner with a tag stripper like wp_strip_all_tags(): script contents go too, and the result is trimmed.
     */
    private function cleaner(): TextCleaner
    {
        return new TextCleaner(static function (string $text): string {
            $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);

            return trim(strip_tags($text));
        });
    }
}
