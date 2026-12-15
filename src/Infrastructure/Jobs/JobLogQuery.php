<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own queue table; the log must show its current state.

/**
 * The execution log of the jobs screen (specs/admin-api.md J1 `lastLog`, J2), read from the queue itself: every job
 * the runner has started (`attempts > 0`) is a run, newest start first. A job that waits for a retry shows its
 * failed attempt. The runner deletes finished jobs after seven days (JobRunner::KEEP_FINISHED_MS), the original
 * log's retention, so the table stays small. The type filter is sent hex-encoded (SearchText): a type with text no
 * job type holds finds no run instead of failing.
 */
final class JobLogQuery extends Repository
{
    /**
     * Number of runs.
     *
     * @param string|null  $type     A job type, or null for all.
     * @param list<string> $statuses JobStatus values (one or two), or empty for all.
     * @throws DatabaseError
     */
    public function count(?string $type, array $statuses): int
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        [$any, $first, $second] = self::statusArgs($statuses);
        $typeHex = SearchText::hex($type ?? '');
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE attempts > 0
                AND (%s = \'\' OR type = CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_bin)
                AND (%d = 1 OR status = %s OR status = %s)',
                $table,
                $typeHex,
                $typeHex,
                $any,
                $first,
                $second
            )
        );
        $this->failOn(true, $table, 'read from');

        return (int) $count;
    }

    /**
     * A page of runs, newest start first.
     *
     * @param string|null  $type     A job type, or null for all.
     * @param list<string> $statuses JobStatus values (one or two), or empty for all.
     * @return list<JobRecord>
     * @throws DatabaseError
     */
    public function page(?string $type, array $statuses, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        [$any, $first, $second] = self::statusArgs($statuses);
        $typeHex = SearchText::hex($type ?? '');
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE attempts > 0
                AND (%s = \'\' OR type = CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_bin)
                AND (%d = 1 OR status = %s OR status = %s)
                ORDER BY started_at DESC, _id DESC LIMIT %d OFFSET %d',
                $table,
                $typeHex,
                $typeHex,
                $any,
                $first,
                $second,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): JobRecord => JobRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The latest run of a type, or null when none started.
     *
     * @throws DatabaseError
     */
    public function latest(string $type): ?JobRecord
    {
        $runs = $this->page($type, [], 0, 1);

        return $runs[0] ?? null;
    }

    /**
     * The status condition's arguments: whether any status matches, and two statuses (the one given twice).
     *
     * @param list<string> $statuses
     * @return array{int, string, string}
     */
    private static function statusArgs(array $statuses): array
    {
        $first = (string) ($statuses[0] ?? '');

        return [[] === $statuses ? 1 : 0, $first, (string) ($statuses[1] ?? $first)];
    }
}
// phpcs:enable
