<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Comments;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\CodeSegments;

/**
 * Covers the code a comment keeps on save (plan specs/rich-content.md §5.3, §5.8; decision D133 item 8).
 */
final class CodeSegmentsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<array{bool, string}>}>
     */
    public static function texts(): iterable
    {
        yield 'no code' => ['plain <b>text</b>', [[false, 'plain <b>text</b>']]];
        yield 'a fence with its fence lines' => [
            "a\n```js\nx<y\n\n```\nb",
            [[false, "a\n"], [true, "```js\nx<y\n\n```\n"], [false, 'b']],
        ];
        yield 'a longer closing fence closes' => ["````\na\n`````\nb", [[true, "````\na\n`````\n"], [false, 'b']]];
        yield 'a shorter or other fence does not close' => [
            "````\n```\n~~~~\n",
            [[true, "````\n```\n~~~~\n"]],
        ];
        yield 'a backtick in the info string opens no fence' => ["``` a`b\nx", [[false, "``` a`b\nx"]]];
        yield 'tildes with any info string' => ["~~~ a`b\nx\n~~~", [[true, "~~~ a`b\nx\n~~~"]]];
        yield 'spans of the same length' => [
            'a `x` b ``y`z`` c',
            [[false, 'a '], [true, '`x`'], [false, ' b '], [true, '``y`z``'], [false, ' c']],
        ];
        yield 'an unmatched run is text' => ['a `` b ` c', [[false, 'a `` b ` c']]];
        yield 'a quote line opens no fence' => ["> ```\n> x", [[false, "> ```\n> x"]]];
        yield 'CRLF lines' => ["```\r\nx\r\n```\r\ny", [[true, "```\r\nx\r\n```\r\n"], [false, 'y']]];
    }

    /**
     * @dataProvider texts
     *
     * @param list<array{bool, string}> $expected
     */
    public function testSplitsCodeFromText(string $text, array $expected): void
    {
        $segments = CodeSegments::split($text);

        self::assertSame(
            array_values(array_filter($expected, static fn (array $segment): bool => '' !== $segment[1])),
            array_map(static fn (array $segment): array => [$segment['code'], $segment['text']], $segments)
        );
        self::assertSame($text, implode('', array_column($segments, 'text')));
    }

    public function testRunsInLinearTime(): void
    {
        $text = str_repeat('` `` ``` ', 20000) . "\n" . str_repeat("```\n", 5000);
        $start = microtime(true);
        $segments = CodeSegments::split($text);

        self::assertSame($text, implode('', array_column($segments, 'text')));
        self::assertLessThan(2.0, microtime(true) - $start);
    }
}
