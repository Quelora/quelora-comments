<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Notifications\Email;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Notifications\Email\EmailColors;

/**
 * The template's colors (specs/services.md §15.8, decision D155): only hexadecimal colors of known names reach the
 * style sheet, whether they come from the branding or from the `quelora_comments_email_colors` filter.
 */
final class EmailColorsTest extends TestCase
{
    public function testTheDefaultsAreTheOriginalTemplatesColors(): void
    {
        $this->assertSame([
            'primary' => '#1fa8f5',
            'text' => '#333333',
            'background' => '#F4F6F8',
            'container' => '#FFFFFF',
            'secondaryText' => '#8899A6',
            'border' => '#EEEEEE',
        ], EmailColors::DEFAULTS);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function values(): iterable
    {
        yield 'short' => ['#abc', true];
        yield 'long' => ['#0a7d4f', true];
        yield 'upper case' => ['#0A7D4F', true];
        yield 'no hash' => ['0a7d4f', false];
        yield 'four digits' => ['#abcd', false];
        yield 'eight digits' => ['#0a7d4fff', false];
        yield 'named color' => ['red', false];
        yield 'function' => ['rgb(0, 0, 0)', false];
        yield 'closing the declaration' => ['#fff; background: url(https://tracker.example/)', false];
        yield 'closing the style sheet' => ['#fff</style><script>', false];
        yield 'trailing line break' => ["#ffffff\n", false];
        yield 'surrounding space' => [' #ffffff', false];
        yield 'empty' => ['', false];
        yield 'not a string' => [0xffffff, false];
        yield 'null' => [null, false];
    }

    /**
     * @dataProvider values
     */
    public function testOnlyHexadecimalColorsPass(mixed $value, bool $valid): void
    {
        $this->assertSame($valid, EmailColors::isHex($value));
    }

    public function testMergeTakesValidColorsOfKnownNamesOnly(): void
    {
        $merged = EmailColors::merge(EmailColors::DEFAULTS, [
            'primary' => '#0a7d4f',
            'text' => 'red',
            'border' => '#000',
            'unknown' => '#123456',
            'background' => ['#fff'],
        ]);

        $this->assertSame([
            'primary' => '#0a7d4f',
            'text' => '#333333',
            'background' => '#F4F6F8',
            'container' => '#FFFFFF',
            'secondaryText' => '#8899A6',
            'border' => '#000',
        ], $merged);
    }

    public function testAChangeThatIsNotAnArrayChangesNothing(): void
    {
        foreach ([null, false, '#000000', 42] as $changes) {
            $this->assertSame(EmailColors::DEFAULTS, EmailColors::merge(EmailColors::DEFAULTS, $changes));
        }
    }
}
