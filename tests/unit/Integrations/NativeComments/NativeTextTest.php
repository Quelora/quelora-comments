<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Integrations\NativeComments;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\TextCleaner;
use Quelora\Comments\Integrations\NativeComments\NativeText;

/**
 * Covers the text a native WordPress comment is imported with (stage 4.8): plain text, cleaned as every comment.
 */
final class NativeTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function contents(): iterable
    {
        yield 'plain text' => ['Nice post, thanks.', 'Nice post, thanks.'];
        yield 'allowed tags removed, their text kept' => [
            'Read <a href="https://example.org/">this</a>, <strong>really</strong>.',
            'Read this, really.',
        ];
        yield 'entities decoded' => ['Tom &amp; Jerry &#8220;quoted&#8221; caf&eacute;', 'Tom & Jerry “quoted” café'];
        yield 'a decoded less-than sign stays' => ['a &lt; b', 'a < b'];
        yield 'escaped markup is not revived' => ['&lt;script&gt;alert(1)&lt;/script&gt;Hi', 'Hi'];
        yield 'markup goes' => ['<script>alert(1)</script><img src="x" onerror="y">Hi', 'Hi'];
        yield 'line break tags become newlines' => ['one<br>two<br />three', "one\ntwo\nthree"];
        yield 'paragraphs become blank lines, collapsed' => ["<p>one</p>\n\n<p>two</p>", "one\n\ntwo"];
        yield 'windows newlines' => ["one\r\ntwo", "one\ntwo"];
        yield 'emoji stay' => ['Great 👍', 'Great 👍'];
        yield 'only markup' => ['<img src="x">', ''];
        yield 'blank' => ["  \n ", ''];
    }

    /**
     * @dataProvider contents
     */
    public function testImportsWhatAReaderSawAsPlainText(string $content, string $expected): void
    {
        self::assertSame($expected, $this->text()->plain($content));
    }

    /**
     * The converter with a tag stripper like wp_strip_all_tags(): script contents go too, and the result is trimmed.
     */
    private function text(): NativeText
    {
        return new NativeText(new TextCleaner(static function (string $text): string {
            $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text);

            return trim(strip_tags($text));
        }));
    }
}
