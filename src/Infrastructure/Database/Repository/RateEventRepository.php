<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateEvents;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; a rate limit must see fresh counts.

/**
 * `quelora_rate_events` (migration 8, decision D88): one row per bucket (a limiter and an actor, hashed) and fixed
 * window, with the number of events counted in it. Counting is one upsert, reading one statement, and rows older
 * than the longest window are pruned hourly (RateEventPrune). The same table holds the comment list reads per address
 * (ReadCountRepository, decision D140), under buckets of their own that are pruned after a longer retention.
 */
final class RateEventRepository extends Repository implements RateEvents
{
    /**
     * {@inheritDoc}
     *
     * One statement with one primary-key lookup per window, as scalar subqueries (NULL for a window without a row),
     * each named after its position: unnamed, two of them could share MySQL's generated column name and be merged
     * by wpdb. RecentWrites reads a write's events with the same subquery.
     *
     * @throws DatabaseError
     */
    public function counts(array $windows): array
    {
        if ([] === $windows) {
            return [];
        }
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $arguments = [];
        foreach ($windows as $index => $window) {
            array_push($arguments, $table, $window->bucket, $window->start, 'window_' . $index);
        }
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- four per window, above.
            $wpdb->prepare(
                'SELECT ' . implode(
                    ', ',
                    array_fill(
                        0,
                        count($windows),
                        '(SELECT event_count FROM %i WHERE bucket = %s AND window_start = %d) AS %i'
                    )
                ),
                $arguments
            ),
            ARRAY_A
        );
        $this->failOn(true, $table, 'read from');

        return self::windowCounts(is_array($row) ? $row : [], count($windows));
    }

    /**
     * {@inheritDoc}
     *
     * `INSERT … ON DUPLICATE KEY UPDATE`: the first event of a window creates its row, the next ones add to it, and
     * concurrent requests never lose a count.
     *
     * @throws DatabaseError
     */
    public function add(array $windows): void
    {
        if ([] === $windows) {
            return;
        }
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $arguments = [$table];
        foreach ($windows as $window) {
            array_push($arguments, $window->bucket, $window->start);
        }
        $wpdb = $this->db;
        $result = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- two per window, added above.
            $wpdb->prepare(
                'INSERT INTO %i (bucket, window_start, event_count) VALUES '
                . implode(', ', array_fill(0, count($windows), '(%s, %d, 1)'))
                . ' ON DUPLICATE KEY UPDATE event_count = event_count + 1',
                $arguments
            )
        );
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * Deletes up to `$limit` rows of windows that started before the instant; returns how many. Either the limiters'
     * hashed buckets or the read buckets (ReadBucket, decision D140), which are kept longer.
     *
     * @param int  $before Epoch seconds.
     * @param bool $reads  True for the read buckets, false for the others.
     * @throws DatabaseError
     */
    public function deleteBefore(int $before, int $limit, bool $reads = false): int
    {
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $wpdb = $this->db;
        $pattern = $wpdb->esc_like(ReadBucket::PREFIX) . '%';
        $limit = max(1, $limit);
        if ($reads) {
            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE window_start < %d AND bucket LIKE %s LIMIT %d',
                $table,
                $before,
                $pattern,
                $limit
            ));
        } else {
            $deleted = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE window_start < %d AND bucket NOT LIKE %s LIMIT %d',
                $table,
                $before,
                $pattern,
                $limit
            ));
        }
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * The counts of a row whose columns `window_0`, `window_1`, … hold the windows' counts (NULL: no events).
     *
     * @param array<string, mixed> $row
     * @return list<int>
     */
    public static function windowCounts(array $row, int $windows): array
    {
        $counts = [];
        for ($index = 0; $index < $windows; ++$index) {
            $count = $row['window_' . $index] ?? null;
            $counts[] = is_numeric($count) ? (int) $count : 0;
        }

        return $counts;
    }
}
