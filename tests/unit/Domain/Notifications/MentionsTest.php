<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Domain\Notifications;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Domain\Notifications\Mentions;

/**
 * Covers the `@name` mentions a comment notifies (decision D7).
 */
final class MentionsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        yield 'one' => ['Hola @fixtureone, gracias', ['fixtureone']];
        yield 'several, in order, once each' => ['@ana y @bob, otra vez @ana', ['ana', 'bob']];
        yield 'too short' => ['@ab', []];
        yield 'too long' => ['@abcdefghijklmnop', []];
        yield 'an e-mail address mentions nobody' => ['escribe a ana@example.com', []];
        yield 'a double at sign mentions nobody' => ['@@ana', []];
        yield 'none' => ['sin menciones', []];
    }

    /**
     * @dataProvider texts
     * @param list<string> $expected
     */
    public function testFindsNames(string $text, array $expected): void
    {
        self::assertSame($expected, Mentions::names($text));
    }

    public function testReadsAtMostTenNames(): void
    {
        $text = implode(' ', array_map(static fn (int $i): string => '@name' . $i, range(1, 12)));

        self::assertCount(Mentions::MAX, Mentions::names($text));
    }
}
