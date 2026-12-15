<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

use Quelora\Comments\Infrastructure\Usage\ExternalSpend;
use Quelora\Comments\Infrastructure\Usage\RouteFamily;
use Quelora\Comments\Infrastructure\Usage\UsageMetric;

/**
 * The usage table's daily rows as the Usage tab and the advice read them (specs/usage-capacity.md §4.1): one point
 * per day from the first day with data (at most RANGE_DAYS ago) to today, days without rows as zeros; the route
 * families of the last WEEK_DAYS; and that week's figures, on which the advice and the Site Health checks decide.
 *
 * Pure: it receives the rows UsageRepository::days() read.
 */
final class UsageSummary
{
    /** Days the tab shows. */
    public const RANGE_DAYS = 90;

    /** Days the advice reads. */
    public const WEEK_DAYS = 7;

    /** @var list<array<string, mixed>> */
    private array $points = [];

    /** @var array<string, array{reads: int, writes: int, samples: int, time_us: int, queries: int, peak: int}> */
    private array $families = [];

    /** @var array<string, int> */
    private array $week = [];

    /**
     * @param list<array{day: int, metric: string, events: int, samples: int, time_us: int, queries: int,
     *                   units: int, peak: int}> $rows The daily rows.
     * @param int $today The local day of today, as Unix days.
     */
    public function __construct(array $rows, private int $today)
    {
        $byDay = [];
        $first = null;
        foreach ($rows as $row) {
            if ($row['day'] > $today || $row['day'] <= $today - self::RANGE_DAYS) {
                continue;
            }
            $byDay[$row['day']][$row['metric']] = $row;
            $first = null === $first ? $row['day'] : min($first, $row['day']);
        }
        $this->build($byDay, $first ?? $today);
    }

    /**
     * The daily points, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function points(): array
    {
        return $this->points;
    }

    /**
     * The route families of the last week, busiest first, each with its reads and writes (estimated), its average
     * time and queries per measured request, and its peak memory.
     *
     * @return list<array{family: string, reads: int, writes: int, timeMs: float, queries: float, memoryKb: int}>
     */
    public function families(): array
    {
        $families = [];
        foreach ($this->families as $family => $totals) {
            $families[] = [
                'family' => $family,
                'reads' => $totals['reads'],
                'writes' => $totals['writes'],
                'timeMs' => self::average($totals['time_us'], $totals['samples'], 1000),
                'queries' => self::average($totals['queries'], $totals['samples']),
                'memoryKb' => $totals['peak'],
            ];
        }
        usort($families, static fn (array $a, array $b): int => ($b['reads'] + $b['writes'])
            <=> ($a['reads'] + $a['writes']));

        return $families;
    }

    /**
     * The last week's figures: `days` (with data, at least 1), `requestsPerDay`, `timeMs` (average per measured
     * request), `memoryKb` (peak), `overdue` (peak seconds), `backlog` (peak jobs), `lateness` (peak seconds),
     * `callsPerDay`, and `calls.<service>` per day.
     *
     * @return array<string, int>
     */
    public function week(): array
    {
        return $this->week;
    }

    /**
     * @param array<int, array<string, array{events: int, samples: int, time_us: int, queries: int, units: int,
     *                                       peak: int}>> $byDay
     */
    private function build(array $byDay, int $first): void
    {
        $weekStart = $this->today - self::WEEK_DAYS + 1;
        $week = ['requests' => 0, 'samples' => 0, 'time_us' => 0, 'memoryKb' => 0, 'overdue' => 0, 'backlog' => 0,
            'lateness' => 0, 'calls' => 0];
        $calls = array_fill_keys(ExternalSpend::SERVICES, 0);
        for ($day = $first; $day <= $this->today; ++$day) {
            $metrics = $byDay[$day] ?? [];
            $point = self::point($day, $metrics);
            $this->points[] = $point;
            if ($day < $weekStart) {
                continue;
            }
            foreach ($metrics as $metric => $row) {
                $this->addFamily($metric, $row);
            }
            $week['requests'] += $point['reads'] + $point['writes'];
            $week['samples'] += $point['samples'];
            $week['time_us'] += $point['timeUs'];
            $week['memoryKb'] = max($week['memoryKb'], $point['memoryKb']);
            $week['overdue'] = max($week['overdue'], $point['overdue']);
            $week['backlog'] = max($week['backlog'], $point['backlog']);
            $week['lateness'] = max($week['lateness'], $point['lateness']);
            foreach (ExternalSpend::SERVICES as $service) {
                $calls[$service] += $point['calls'][$service];
                $week['calls'] += $point['calls'][$service];
            }
        }
        $days = max(1, min(self::WEEK_DAYS, $this->today - $first + 1));
        $this->week = [
            'days' => $days,
            'requestsPerDay' => intdiv($week['requests'], $days),
            'timeMs' => (int) round(self::average($week['time_us'], $week['samples'], 1000)),
            'memoryKb' => $week['memoryKb'],
            'overdue' => $week['overdue'],
            'backlog' => $week['backlog'],
            'lateness' => $week['lateness'],
            'callsPerDay' => intdiv($week['calls'], $days),
        ];
        foreach ($calls as $service => $count) {
            $this->week['calls.' . $service] = intdiv($count, $days);
        }
        foreach ($this->points as &$point) {
            unset($point['samples'], $point['timeUs']);
        }
    }

    /**
     * One day's point.
     *
     * @param array<string, array{events: int, samples: int, time_us: int, queries: int, units: int,
     *                            peak: int}> $metrics
     * @return array<string, mixed>
     */
    private static function point(int $day, array $metrics): array
    {
        $reads = 0;
        $writes = 0;
        $samples = 0;
        $timeUs = 0;
        $queries = 0;
        $memory = 0;
        $calls = array_fill_keys(ExternalSpend::SERVICES, 0);
        $characters = 0;
        foreach ($metrics as $metric => $row) {
            if (str_starts_with($metric, UsageMetric::REST)) {
                if (str_ends_with($metric, '.write')) {
                    $writes += $row['events'];
                } else {
                    $reads += $row['events'];
                }
                $samples += $row['samples'];
                $timeUs += $row['time_us'];
                $queries += $row['queries'];
                $memory = max($memory, $row['peak']);
            } elseif (str_starts_with($metric, UsageMetric::SPEND)) {
                $service = substr($metric, strlen(UsageMetric::SPEND));
                if (isset($calls[$service])) {
                    $calls[$service] += $row['events'];
                    $characters += $row['units'];
                }
            }
        }

        return [
            'date' => gmdate('Y-m-d', $day * 86400),
            'reads' => $reads,
            'writes' => $writes,
            'samples' => $samples,
            'timeUs' => $timeUs,
            'timeMs' => self::average($timeUs, $samples, 1000),
            'queries' => self::average($queries, $samples),
            'memoryKb' => $memory,
            'overdue' => ($metrics[UsageMetric::CRON_OVERDUE] ?? null)['peak'] ?? 0,
            'backlog' => ($metrics[UsageMetric::JOBS_BACKLOG] ?? null)['peak'] ?? 0,
            'lateness' => ($metrics[UsageMetric::JOBS_LATENESS] ?? null)['peak'] ?? 0,
            'calls' => $calls,
            'characters' => $characters,
        ];
    }

    /**
     * @param array{events: int, samples: int, time_us: int, queries: int, units: int, peak: int} $row
     */
    private function addFamily(string $metric, array $row): void
    {
        $parts = explode('.', $metric);
        if (3 !== count($parts) || 'rest' !== $parts[0] || !in_array($parts[1], RouteFamily::ALL, true)) {
            return;
        }
        $family = $parts[1];
        $totals = $this->families[$family] ?? ['reads' => 0, 'writes' => 0, 'samples' => 0, 'time_us' => 0,
            'queries' => 0, 'peak' => 0];
        $totals['write' === $parts[2] ? 'writes' : 'reads'] += $row['events'];
        $totals['samples'] += $row['samples'];
        $totals['time_us'] += $row['time_us'];
        $totals['queries'] += $row['queries'];
        $totals['peak'] = max($totals['peak'], $row['peak']);
        $this->families[$family] = $totals;
    }

    /**
     * A sum divided by its count (and a unit), rounded to one decimal; 0 without a count.
     */
    private static function average(int $sum, int $count, int $unit = 1): float
    {
        return $count > 0 ? round($sum / $count / $unit, 1) : 0.0;
    }
}
