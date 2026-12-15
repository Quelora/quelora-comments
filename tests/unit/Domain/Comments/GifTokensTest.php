<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Comments;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Comments\GifTokens;

/**
 * The GIF forms the widget renders (specs/services.md §13.6), which a GIF check refuses in a comment
 * (specs/gamification.md §9.4).
 */
final class GifTokensTest extends TestCase
{
    /**
     * @dataProvider gifs
     */
    public function testFindsTheFormsTheWidgetRenders(string $text): void
    {
        self::assertTrue(GifTokens::found($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function gifs(): array
    {
        return [
            'picker notation' => ['Mira esto ![GIF](giphy|abc123XYZ)'],
            'picker notation with a size' => ['![funny](giphy|abc123|200x100) jaja'],
            'media URL' => ['https://media.giphy.com/media/abc123/giphy.gif'],
            'numbered media host' => ['see https://media2.giphy.com/media/abc123/giphy.gif'],
            'page URL' => ['https://giphy.com/gifs/cat-funny-abc123'],
            // The ways CommonMark lets the same notation be written (security review S-24).
            'escaped bar' => ['![GIF](giphy\\|abc123)'],
            'numeric reference for the bar' => ['![GIF](giphy&#124;abc123)'],
            'hexadecimal reference for the bar' => ['![GIF](giphy&#x7C;abc123)'],
            'named reference for the bar' => ['![GIF](giphy&vert;abc123)'],
            'a reference inside a reference (refused: erring safe)' => ['![GIF](giphy&amp;#124;abc123)'],
            'spaces inside the parentheses' => ['![GIF](   giphy|abc123   )'],
            'leading spaces on the line' => ['   ![GIF](giphy|abc123)'],
            'destination on the next line' => ["![GIF](\ngiphy|abc123)"],
            'angle brackets' => ['![GIF](<giphy|abc123>)'],
            'title' => ['![GIF](giphy|abc123 "a title")'],
            'reference definition' => ["![GIF][g]\n\n[g]: giphy|abc123"],
            'reference definition with a title' => ["![x][g]\n\n[g]: <giphy|abc123> 'title'"],
            'escaped media URL' => ['https\\://media.giphy.com/media/abc123/giphy.gif'],
            'media URL with a reference' => ['https&#58;//media.giphy.com/media/abc123/giphy.gif'],
            'upper case' => ['![GIF](GIPHY|abc123)'],
        ];
    }

    /**
     * @dataProvider plain
     */
    public function testIgnoresTextWithoutAGif(string $text): void
    {
        self::assertFalse(GifTokens::found($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plain(): array
    {
        return [
            'words' => ['I love giphy and GIFs'],
            'image markdown' => ['![photo](https://example.com/a.gif)'],
            'other host' => ['https://example.com/media/giphy.gif'],
            'the word and a bar apart' => ['giphy is fun | really'],
            'escaped text without a GIF' => ['a \\* star and &amp; an ampersand'],
        ];
    }
}
