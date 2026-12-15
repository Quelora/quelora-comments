<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Database;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;

/**
 * Covers the conversion between epoch milliseconds and stored `datetime(3)` text.
 */
final class SqlDateTimeTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function instants(): iterable
    {
        yield 'epoch' => [0, '1970-01-01 00:00:00.000'];
        yield 'milliseconds kept' => [1796428800123, '2026-12-05 00:00:00.123'];
        yield 'single-digit milliseconds padded' => [1796428800007, '2026-12-05 00:00:00.007'];
        yield 'before 1970' => [-1, '1969-12-31 23:59:59.999'];
    }

    /**
     * @dataProvider instants
     */
    public function testConvertsBothWays(int $milliseconds, string $text): void
    {
        self::assertSame($text, SqlDateTime::fromMilliseconds($milliseconds));
        self::assertSame($milliseconds, SqlDateTime::toMilliseconds($text));
    }

    public function testReadsValuesWithoutOrWithLongerFractions(): void
    {
        self::assertSame(1796428800000, SqlDateTime::toMilliseconds('2026-12-05 00:00:00'));
        self::assertSame(1796428800120, SqlDateTime::toMilliseconds('2026-12-05 00:00:00.12'));
        self::assertSame(1796428800123, SqlDateTime::toMilliseconds('2026-12-05 00:00:00.123456'));
    }

    public function testIgnoresThePhpTimeZone(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Argentina/Buenos_Aires');
        try {
            self::assertSame('2026-12-05 00:00:00.000', SqlDateTime::fromMilliseconds(1796428800000));
            self::assertSame(1796428800000, SqlDateTime::toMilliseconds('2026-12-05 00:00:00.000'));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testRejectsOtherFormats(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SqlDateTime::toMilliseconds('2026-12-05T00:00:00Z');
    }
}
