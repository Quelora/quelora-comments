<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Text;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Text\JsString;

/**
 * Covers the JavaScript string length and conversion helpers.
 */
final class JsStringTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function lengths(): iterable
    {
        yield 'empty' => ['', 0];
        yield 'ascii' => ['abc', 3];
        yield 'accented letters count once' => ['ñandú', 5];
        yield 'an emoji counts twice' => ['🔑', 2];
        yield 'mixed' => ["a🔑\u{00e9}", 4];
        yield 'invalid UTF-8 counts bytes' => ["\xff\xfe", 2];
    }

    /**
     * @dataProvider lengths
     */
    public function testMeasuresUtf16CodeUnits(string $value, int $expected): void
    {
        self::assertSame($expected, JsString::length($value));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function conversions(): iterable
    {
        yield 'string' => ['x', 'x'];
        yield 'null' => [null, 'null'];
        yield 'boolean' => [false, 'false'];
        yield 'integer' => [42, '42'];
        yield 'integral float' => [5.0, '5'];
        yield 'fraction' => [0.5, '0.5'];
        yield 'list' => [['a', null, 1], 'a,,1'];
        yield 'object' => [['k' => 'v'], '[object Object]'];
    }

    /**
     * @dataProvider conversions
     */
    public function testConvertsLikeJavaScriptString(mixed $value, string $expected): void
    {
        self::assertSame($expected, JsString::of($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function trims(): iterable
    {
        yield 'ascii whitespace' => [" \t\n a b \r\n", 'a b'];
        yield 'no-break space and ideographic space' => ["\u{00a0}\u{3000}name\u{2003}", 'name'];
        yield 'byte order mark' => ["\u{feff}name\u{feff}", 'name'];
        yield 'line and paragraph separators' => ["\u{2028}name\u{2029}", 'name'];
        yield 'inner whitespace stays' => ["a\u{00a0}b", "a\u{00a0}b"];
        yield 'zero-width space is not whitespace in JavaScript' => ["\u{200b}x", "\u{200b}x"];
        yield 'empty' => ['', ''];
    }

    /**
     * @dataProvider trims
     */
    public function testTrimsLikeJavaScript(string $value, string $expected): void
    {
        self::assertSame($expected, JsString::trim($value));
    }
}
