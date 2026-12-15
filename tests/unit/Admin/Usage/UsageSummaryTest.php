<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Unit\Admin\Usage;

use PHPUnit\Framework\TestCase;
use Quelora\Comments\Admin\Usage\UsageSummary;

/**
 * The daily rows become the Usage tab's points (from the first day with data to today, gaps as zeros, at most 90
 * days), the families of the last week and that week's figures the advice decides on.
 */
final class UsageSummaryTest extends TestCase
{
    private const TODAY = 20000;

    /**
     * @param array<string, int> $values
     * @return array{day: int, metric: string, events: int, samples: int, time_us: int, queries: int, units: int,
     *               peak: int}
     */
    private static function row(int $day, string $metric, array $values = []): array
    {
        return $values + ['day' => $day, 'metric' => $metric, 'events' => 0, 'samples' => 0, 'time_us' => 0,
            'queries' => 0, 'units' => 0, 'peak' => 0];
    }

    public function testDaysRunFromTheFirstMeasureToTodayWithGapsAsZeros(): void
    {
        $summary = new UsageSummary([
            self::row(self::TODAY - 3, 'rest.threads.read', ['events' => 100, 'samples' => 10, 'time_us' => 50000,
                'queries' => 30, 'peak' => 20480]),
            self::row(self::TODAY - 3, 'rest.comments.write', ['events' => 20, 'samples' => 2, 'time_us' => 40000,
                'queries' => 20, 'peak' => 30720]),
            self::row(self::TODAY - 1, 'spend.translation', ['events' => 4, 'units' => 900]),
            self::row(self::TODAY - 1, 'jobs.backlog', ['samples' => 3, 'units' => 9, 'peak' => 7]),
            self::row(self::TODAY, 'cron.overdue', ['samples' => 2, 'units' => 700, 'peak' => 650]),
            // Outside the range: older than 90 days, or in the future.
            self::row(self::TODAY - 90, 'rest.threads.read', ['events' => 999]),
            self::row(self::TODAY + 1, 'rest.threads.read', ['events' => 999]),
        ], self::TODAY);

        $points = $summary->points();
        self::assertCount(4, $points);
        self::assertSame(gmdate('Y-m-d', (self::TODAY - 3) * 86400), $points[0]['date']);
        self::assertSame([100, 20], [$points[0]['reads'], $points[0]['writes']]);
        self::assertSame(7.5, $points[0]['timeMs'], '90 ms over 12 measured requests.');
        self::assertSame(4.2, $points[0]['queries']);
        self::assertSame(30720, $points[0]['memoryKb']);
        self::assertSame(0, $points[1]['reads'], 'A day without rows is zero.');
        self::assertSame(4, $points[2]['calls']['translation']);
        self::assertSame(900, $points[2]['characters']);
        self::assertSame(7, $points[2]['backlog']);
        self::assertSame(650, $points[3]['overdue']);
        self::assertArrayNotHasKey('samples', $points[0]);

        $week = $summary->week();
        self::assertSame(4, $week['days']);
        self::assertSame(30, $week['requestsPerDay'], '120 requests over the 4 days measured.');
        self::assertSame(8, $week['timeMs']);
        self::assertSame(30720, $week['memoryKb']);
        self::assertSame(650, $week['overdue']);
        self::assertSame(7, $week['backlog']);
        self::assertSame(1, $week['callsPerDay']);
        self::assertSame(1, $week['calls.translation']);

        $families = $summary->families();
        self::assertSame(['threads', 'comments'], array_column($families, 'family'), 'Busiest first.');
        self::assertSame(['family' => 'comments', 'reads' => 0, 'writes' => 20, 'timeMs' => 20.0, 'queries' => 10.0,
            'memoryKb' => 30720], $families[1]);
    }

    public function testTheWeekIsTheLastSevenDays(): void
    {
        $rows = [];
        for ($day = self::TODAY - 20; $day <= self::TODAY; ++$day) {
            $rows[] = self::row($day, 'rest.config.read', ['events' => $day >= self::TODAY - 6 ? 70 : 7000]);
        }
        $summary = new UsageSummary($rows, self::TODAY);

        self::assertCount(21, $summary->points());
        self::assertSame(7, $summary->week()['days']);
        self::assertSame(70, $summary->week()['requestsPerDay']);
        self::assertSame(490, $summary->families()[0]['reads']);
    }

    public function testNoRowsGiveTodayAlone(): void
    {
        $summary = new UsageSummary([], self::TODAY);

        self::assertCount(1, $summary->points());
        self::assertSame(0, $summary->week()['requestsPerDay']);
        self::assertSame([], $summary->families());
    }
}
