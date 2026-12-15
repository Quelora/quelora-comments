<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table, written once per sampled request.

/**
 * `quelora_usage` (migration 10, stage 10): one row per hour and metric. A request's buffer is one upsert, the Usage
 * tab reads days of rows in one statement, and the hourly event deletes the hours older than the retention
 * (specs/usage-capacity.md §3).
 */
final class UsageRepository extends Repository
{
    /**
     * Adds the deltas to their metric's row of the hour: `INSERT … ON DUPLICATE KEY UPDATE`, so concurrent requests
     * never lose a count. One statement whatever the number of metrics.
     *
     * @param int              $hourStart The hour's start, in Unix seconds (a multiple of 3600).
     * @param list<UsageDelta> $deltas    At most one per metric.
     * @throws DatabaseError
     */
    public function add(int $hourStart, array $deltas): void
    {
        if ([] === $deltas) {
            return;
        }
        $table = $this->table(TableRegistry::USAGE);
        $arguments = [$table];
        foreach ($deltas as $delta) {
            array_push(
                $arguments,
                $hourStart,
                $delta->metric,
                $delta->events,
                $delta->samples,
                $delta->timeUs,
                $delta->queries,
                $delta->units,
                $delta->peak
            );
        }
        $wpdb = $this->db;
        $result = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- eight per delta, above.
            $wpdb->prepare(
                'INSERT INTO %i (hour_start, metric, events, samples, time_us, queries, units, peak) VALUES '
                . implode(', ', array_fill(0, count($deltas), '(%d, %s, %d, %d, %d, %d, %d, %d)'))
                . ' ON DUPLICATE KEY UPDATE events = events + VALUES(events), samples = samples + VALUES(samples),'
                . ' time_us = time_us + VALUES(time_us), queries = queries + VALUES(queries),'
                . ' units = units + VALUES(units), peak = GREATEST(peak, VALUES(peak))',
                $arguments
            )
        );
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * The rows since an hour, summed per day and metric: days start at midnight of the given offset from UTC (the
     * site's timezone), and are numbered as Unix days of that local time.
     *
     * @param int $since  The first hour read, in Unix seconds.
     * @param int $offset The site's offset from UTC, in seconds.
     * @return list<array{day: int, metric: string, events: int, samples: int, time_us: int, queries: int,
     *                    units: int, peak: int}>
     * @throws DatabaseError
     */
    public function days(int $since, int $offset): array
    {
        $table = $this->table(TableRegistry::USAGE);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT FLOOR((hour_start + %d) / 86400) AS day, metric, SUM(events) AS events,
                SUM(samples) AS samples, SUM(time_us) AS time_us, SUM(queries) AS queries, SUM(units) AS units,
                MAX(peak) AS peak
                FROM %i WHERE hour_start >= %d GROUP BY day, metric ORDER BY day, metric',
                $offset,
                $table,
                $since
            ),
            ARRAY_A
        );
        $days = [];
        foreach ($this->allRows($rows, $table) as $row) {
            $days[] = [
                'day' => (int) ($row['day'] ?? 0),
                'metric' => (string) ($row['metric'] ?? ''),
                'events' => (int) ($row['events'] ?? 0),
                'samples' => (int) ($row['samples'] ?? 0),
                'time_us' => (int) ($row['time_us'] ?? 0),
                'queries' => (int) ($row['queries'] ?? 0),
                'units' => (int) ($row['units'] ?? 0),
                'peak' => (int) ($row['peak'] ?? 0),
            ];
        }

        return $days;
    }

    /**
     * The start of the latest hour that has a row of the metric, or null when it has none.
     *
     * @throws DatabaseError
     */
    public function latestHour(string $metric): ?int
    {
        $table = $this->table(TableRegistry::USAGE);
        $wpdb = $this->db;
        $hour = $wpdb->get_var(
            $wpdb->prepare('SELECT MAX(hour_start) FROM %i WHERE metric = %s', $table, $metric)
        );
        $this->failOn(true, $table, 'read from');

        return is_numeric($hour) ? (int) $hour : null;
    }

    /**
     * Deletes up to `$limit` rows of hours that started before the instant; returns how many.
     *
     * @param int $before Unix seconds.
     * @throws DatabaseError
     */
    public function deleteBefore(int $before, int $limit): int
    {
        $table = $this->table(TableRegistry::USAGE);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE hour_start < %d LIMIT %d', $table, $before, max(1, $limit))
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }
}
