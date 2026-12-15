<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Api\Admin\Stats;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Api\Admin\Stats\StatsRange;

/**
 * The date range of the statistics (specs/admin-api.md §3.4) and the plugin's bound on its length.
 */
final class StatsRangeTest extends TestCase
{
    /** 2026-12-05T14:00:00.000Z. */
    private const NOW = 1_796_479_200_000;

    private const DAY = StatsRange::DAY_MS;

    public function testKeepsAValidRange(): void
    {
        $range = StatsRange::of('2026-12-01T00:00:00.000Z', '2026-12-04T23:59:59.999Z', self::NOW);

        self::assertSame(
            ['from' => '2026-12-01T00:00:00.000Z', 'to' => '2026-12-04T23:59:59.999Z'],
            $range->toJson()
        );
        self::assertSame('2026-12-01 00:00:00.000', $range->fromSql());
        self::assertSame('2026-12-04 23:59:59.999', $range->toSql());
        self::assertSame('2026-12-01', $range->firstDay());
        self::assertSame('2026-12-04', $range->lastDay());
    }

    public function testWithoutAValidStartAnswersTheLastSevenDays(): void
    {
        foreach ([null, '', 'not a date', ['2026-12-01']] as $from) {
            $range = StatsRange::of($from, '2026-12-04T00:00:00.000Z', self::NOW);

            self::assertSame(self::NOW - 7 * self::DAY, $range->from);
            self::assertSame(self::NOW, $range->to, 'Also replaces the given end, as the original did.');
        }
    }

    public function testAStartAfterTheEndAnswersTheLastSevenDays(): void
    {
        $range = StatsRange::of('2026-12-05T00:00:00.000Z', '2026-12-04T00:00:00.000Z', self::NOW);

        self::assertSame([self::NOW - 7 * self::DAY, self::NOW], [$range->from, $range->to]);
    }

    public function testAMissingEndIsNow(): void
    {
        $range = StatsRange::of('2026-12-01T00:00:00.000Z', null, self::NOW);

        self::assertSame(self::NOW, $range->to);
        self::assertSame('2026-12-01T00:00:00.000Z', $range->toJson()['from']);
    }

    public function testARangeShorterThanADayIsWidenedBeforeItsEnd(): void
    {
        $range = StatsRange::of('2026-12-04T10:00:00.000Z', '2026-12-04T12:00:00.000Z', self::NOW);

        self::assertSame(
            ['from' => '2026-12-03T12:00:00.000Z', 'to' => '2026-12-04T12:00:00.000Z'],
            $range->toJson()
        );
    }

    public function testARangeLongerThanTheBoundIsShortenedBeforeItsEnd(): void
    {
        $range = StatsRange::of('2000-01-01T00:00:00.000Z', '2026-12-04T00:00:00.000Z', self::NOW);

        self::assertSame(StatsRange::MAX_DAYS * self::DAY, $range->to - $range->from);
        self::assertSame('2026-12-04T00:00:00.000Z', $range->toJson()['to']);

        $year = StatsRange::of('2025-12-04T00:00:00.000Z', '2026-12-04T00:00:00.000Z', self::NOW);
        self::assertSame('2025-12-04T00:00:00.000Z', $year->toJson()['from'], 'A year fits.');
    }

    public function testReadsDatesAsJavaScriptDoes(): void
    {
        $range = StatsRange::of('2026-12-01', '2026-12-03T00:00:00+02:00', self::NOW);

        self::assertSame(
            ['from' => '2026-12-01T00:00:00.000Z', 'to' => '2026-12-02T22:00:00.000Z'],
            $range->toJson()
        );
    }
}
