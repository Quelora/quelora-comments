<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadBucket;
use Quelora\Comments\Infrastructure\Http\RateLimit\ReadCounts;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; a rate limit must see fresh counts.

/**
 * The comment list reads per address in `quelora_rate_events` (decision D140): rows whose bucket is `read:` and the
 * address in hexadecimal (ReadBucket), one per address and minute, kept for the read counts' retention
 * (RateEventPrune). Every statement uses the primary key (bucket, window_start), except topReaders(), which reads
 * the read buckets' range of it.
 */
final class ReadCountRepository extends Repository implements ReadCounts
{
    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function counts(string $bucket, int $minute, int $hour): array
    {
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(CASE WHEN window_start = %d THEN event_count ELSE 0 END), 0) AS minute_count,'
                . ' COALESCE(SUM(event_count), 0) AS hour_count FROM %i WHERE bucket = %s AND window_start >= %d',
                $minute,
                $table,
                $bucket,
                min($minute, $hour)
            ),
            ARRAY_A
        );
        $this->failOn(true, $table, 'read from');
        $row = is_array($row) ? $row : [];

        return [(int) ($row['minute_count'] ?? 0), (int) ($row['hour_count'] ?? 0)];
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function add(string $bucket, int $minute, int $count = 1): void
    {
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $wpdb = $this->db;
        $count = max(1, $count);
        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i (bucket, window_start, event_count) VALUES (%s, %d, %d)'
                . ' ON DUPLICATE KEY UPDATE event_count = event_count + %d',
                $table,
                $bucket,
                $minute,
                $count,
                $count
            )
        );
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function record(string $bucket, int $minute, int $count): void
    {
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $wpdb = $this->db;
        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i (bucket, window_start, event_count) VALUES (%s, %d, %d)'
                . ' ON DUPLICATE KEY UPDATE event_count = GREATEST(event_count, %d)',
                $table,
                $bucket,
                $minute,
                $count,
                $count
            )
        );
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * The addresses with the most comment list reads since an instant, most first: what a "top readers" view lists
     * (and BlockList::add() can block). The statement:
     *
     *     SELECT bucket, SUM(event_count) AS total, MAX(window_start) AS last_minute
     *     FROM {prefix}quelora_rate_events
     *     WHERE bucket LIKE 'read:%' AND window_start >= :since
     *     GROUP BY bucket ORDER BY total DESC, bucket LIMIT :limit
     *
     * The LIKE prefix is a range of the primary key, so only read rows are visited. With a persistent object cache
     * or APCu the counts are rounded down to ReadLimiter::CHART_STEP, and addresses below it in every minute are
     * absent. Without them refused reads are not counted, and an address's reads are sampled while it is below half
     * of its limits (ReadLimiter::sampleRate()): each write then adds the sample rate, so those counts are estimates
     * (exact on average, in steps of the rate) and an address with few reads may be absent or over-counted; at or
     * above half of a limit every admitted read is counted.
     *
     * @param int $since Epoch seconds; at most the retention ago (RateEventPrune::readRetention()).
     * @param int $limit Rows, at most Repository::MAX_PAGE.
     * @return list<array{address: string, reads: int, lastMinute: int}> `lastMinute` in epoch seconds.
     * @throws DatabaseError
     */
    public function topReaders(int $since, int $limit = 20): array
    {
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT bucket, SUM(event_count) AS total, MAX(window_start) AS last_minute FROM %i'
                . ' WHERE bucket LIKE %s AND window_start >= %d GROUP BY bucket ORDER BY total DESC, bucket LIMIT %d',
                $table,
                $wpdb->esc_like(ReadBucket::PREFIX) . '%',
                $since,
                max(1, min(self::MAX_PAGE, $limit))
            ),
            ARRAY_A
        );
        $this->failOn(is_array($rows), $table, 'read from');
        $readers = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $address = ReadBucket::address((string) $row['bucket']);
            if (null !== $address) {
                $readers[] = [
                    'address' => $address,
                    'reads' => (int) $row['total'],
                    'lastMinute' => (int) $row['last_minute'],
                ];
            }
        }

        return $readers;
    }
}
