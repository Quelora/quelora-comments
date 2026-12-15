<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Infrastructure\Http;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * Covers dates in the format of JavaScript's `Date.prototype.toJSON()` (specs/public-api.md §2.9), and date query
 * parameters read as `new Date(value)` (admin `dateFrom`, `dateTo`).
 */
final class ApiDateTest extends TestCase
{
    public function testWritesUtcWithMilliseconds(): void
    {
        self::assertSame('2026-12-05T14:02:08.512Z', ApiDate::fromMilliseconds(1796479328512));
        self::assertSame('2026-12-05T00:00:00.000Z', ApiDate::fromMilliseconds(1796428800000));
        self::assertSame('1970-01-01T00:00:00.000Z', ApiDate::fromMilliseconds(0));
        self::assertSame('1969-12-31T23:59:59.999Z', ApiDate::fromMilliseconds(-1));
    }

    public function testConvertsStoredDatetimes(): void
    {
        self::assertSame('2026-12-05T14:02:08.512Z', ApiDate::fromSql('2026-12-05 14:02:08.512'));
        self::assertSame('2026-12-05T14:02:08.000Z', ApiDate::fromSql('2026-12-05 14:02:08'));
    }

    public function testRejectsWhatIsNotADatetime(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiDate::fromSql('yesterday');
    }

    public function testReadsDateParametersAsStoredDatetimes(): void
    {
        self::assertSame('2026-12-05 14:02:08.512', ApiDate::toSql('2026-12-05T14:02:08.512Z'));
        self::assertSame('2026-12-05 12:02:08.000', ApiDate::toSql('2026-12-05T14:02:08+02:00'));
        self::assertSame('2026-12-05 00:00:00.000', ApiDate::toSql('2026-12-05'));
    }

    public function testIgnoresDateParametersThatAreNotDates(): void
    {
        self::assertNull(ApiDate::toSql(null));
        self::assertNull(ApiDate::toSql(''));
        self::assertNull(ApiDate::toSql('soon'));
        self::assertNull(ApiDate::toSql('2026-13-01'));
        self::assertNull(ApiDate::toSql(['2026-12-05']));
    }
}
