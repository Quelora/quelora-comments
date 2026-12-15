<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own queue table; a cache would defeat the locking.

/**
 * `quelora_jobs`, the internal queue (docs/architecture.md, "Background jobs").
 *
 * Claiming is one conditional UPDATE per job, in autocommit mode: InnoDB serialises concurrent updates of a row, and
 * the second one re-reads the row and no longer matches its WHERE clause, so two runners never take the same job.
 * The claim's `locked_until` doubles as its fencing token: a runner whose claim expired and was taken over can no
 * longer finish, retry or fail the job, because every state change requires the `locked_until` it set.
 */
final class JobRepository extends Repository
{
    /**
     * @throws DuplicateRow  On `PRIMARY`.
     * @throws DatabaseError
     */
    public function insert(JobRecord $job): void
    {
        $this->insertRow(TableRegistry::JOBS, [
            '_id' => $job->id,
            'type' => $job->type,
            'payload' => self::jsonObject($job->payload),
            'status' => $job->status,
            'attempts' => $job->attempts,
            'max_attempts' => $job->maxAttempts,
            'run_after' => $job->runAfter,
            'locked_until' => $job->lockedUntil,
            'last_error' => $job->lastError,
            'created_at' => $job->createdAt,
            'updated_at' => $job->updatedAt,
        ]);
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?JobRecord
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : JobRecord::fromRow($row);
    }

    /**
     * Whether a job of this type waits or runs.
     *
     * @throws DatabaseError
     */
    public function hasOpen(string $type): bool
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE type = %s AND status IN (%s, %s) LIMIT 1',
                $table,
                $type,
                JobStatus::PENDING,
                JobStatus::RUNNING
            )
        );
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * Number of jobs in each status, every status present (0 when none), optionally of one type only.
     *
     * @param string|null $type A job type, or null for every job.
     * @return array<string, int> By JobStatus value, in the order of JobStatus::ALL.
     * @throws DatabaseError
     */
    public function countByStatus(?string $type = null): array
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        // One statement for both cases: an empty type matches every row.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT status, COUNT(*) AS jobs FROM %i WHERE (%s = \'\' OR type = %s) GROUP BY status',
                $table,
                $type ?? '',
                $type ?? ''
            ),
            ARRAY_A
        );
        $counts = array_fill_keys(JobStatus::ALL, 0);
        foreach ($this->allRows($rows, $table) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (isset($counts[$status])) {
                $counts[$status] = (int) ($row['jobs'] ?? 0);
            }
        }

        return $counts;
    }

    /**
     * The state of the jobs of some types: per type, the jobs waiting for their first run (`pending`), waiting for a
     * retry after a failure (`retrying`), running, and given up (`failed`, kept as long as finished jobs are).
     *
     * @param list<string> $types Job types.
     * @return array<string, array{pending: int, retrying: int, running: int, failed: int}> By type, in the given order.
     * @throws DatabaseError
     */
    public function stateOf(array $types): array
    {
        $state = [];
        foreach ($types as $type) {
            $state[$type] = ['pending' => 0, 'retrying' => 0, 'running' => 0, 'failed' => 0];
        }
        if ([] === $types) {
            return $state;
        }
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT type, status, attempts > 0 AS tried, COUNT(*) AS jobs FROM %i
                WHERE status IN (%s, %s, %s) AND type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')
                GROUP BY type, status, tried',
                array_merge([$table, JobStatus::PENDING, JobStatus::RUNNING, JobStatus::FAILED], $types)
            ),
            ARRAY_A
        );
        foreach ($this->allRows($rows, $table) as $row) {
            $type = (string) ($row['type'] ?? '');
            if (!isset($state[$type])) {
                continue;
            }
            $key = match ((string) ($row['status'] ?? '')) {
                JobStatus::PENDING => '1' === (string) ($row['tried'] ?? '') ? 'retrying' : 'pending',
                JobStatus::RUNNING => 'running',
                default => 'failed',
            };
            $state[$type][$key] += (int) ($row['jobs'] ?? 0);
        }

        return $state;
    }

    /**
     * Makes the waiting jobs of a type due now (a retry asked for by hand); returns how many.
     *
     * @throws DatabaseError
     */
    public function makeDue(string $type, string $now): int
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET run_after = %s, updated_at = %s WHERE type = %s AND status = %s AND run_after > %s',
                $table,
                $now,
                $now,
                $type,
                JobStatus::PENDING,
                $now
            )
        );
        $this->failOn($updated, $table, 'update');

        return (int) $updated;
    }

    /**
     * Ids of jobs a runner may claim at `$now`, oldest due first: pending jobs whose time has come, and running jobs
     * whose claim expired (their runner died) with attempts left; jobs of the skipped (paused) types left out.
     *
     * @param list<string> $skipTypes Job types to leave waiting.
     * @return list<string>
     * @throws DatabaseError
     */
    public function dueIds(string $now, int $limit, array $skipTypes = []): array
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        // An empty type never exists (JobRegistry), so it stands for "skip nothing" without a second statement.
        $skipTypes = [] === $skipTypes ? [''] : $skipTypes;
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT _id FROM %i
                WHERE ((status = %s AND run_after <= %s)
                OR (status = %s AND locked_until < %s AND attempts < max_attempts))
                AND type NOT IN (' . implode(', ', array_fill(0, count($skipTypes), '%s')) . ')
                ORDER BY run_after, _id LIMIT %d',
                array_merge(
                    [$table, JobStatus::PENDING, $now, JobStatus::RUNNING, $now],
                    $skipTypes,
                    [self::limit($limit)]
                )
            )
        );
        $this->failOn(true, $table, 'read from');

        return array_values(array_filter($ids, 'is_string'));
    }

    /**
     * Takes the job if it is still claimable: marks it running until `$lockedUntil`, started now, and counts the
     * attempt. Returns the claimed job, or null when another runner took it first.
     *
     * @throws DatabaseError
     */
    public function claim(string $id, string $now, string $lockedUntil): ?JobRecord
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $claimed = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, attempts = attempts + 1, locked_until = %s, updated_at = %s,
                started_at = %s
                WHERE _id = %s AND (
                    (status = %s AND run_after <= %s)
                    OR (status = %s AND locked_until < %s AND attempts < max_attempts)
                )',
                $table,
                JobStatus::RUNNING,
                $lockedUntil,
                $now,
                $now,
                Guard::objectId($id),
                JobStatus::PENDING,
                $now,
                JobStatus::RUNNING,
                $now
            )
        );
        $this->failOn($claimed, $table, 'update');

        return 1 === $claimed ? $this->findById($id) : null;
    }

    /**
     * Ends a claimed job: `success`, `failed`, or `pending` again until `$runAfter` (a retry). Returns false when the
     * claim was lost (it expired and another runner took the job), in which case nothing changes.
     *
     * @param string      $status   JobStatus::SUCCESS, FAILED or PENDING.
     * @param string|null $error    Stored as `last_error`; null clears it.
     * @param string|null $runAfter New `run_after` (retries); null keeps it.
     * @throws DatabaseError
     */
    public function release(
        JobRecord $claimed,
        string $status,
        string $now,
        ?string $error,
        ?string $runAfter = null
    ): bool {
        $table = $this->table(TableRegistry::JOBS);
        Guard::oneOf('status', $status, [JobStatus::SUCCESS, JobStatus::FAILED, JobStatus::PENDING]);
        $wpdb = $this->db;
        // Two statements because prepare() turns a null into '' and `last_error` must become NULL on success.
        if (null === $error) {
            $updated = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET status = %s, locked_until = NULL, last_error = NULL, run_after = %s, updated_at = %s
                WHERE _id = %s AND status = %s AND locked_until = %s',
                $table,
                $status,
                $runAfter ?? $claimed->runAfter,
                $now,
                $claimed->id,
                JobStatus::RUNNING,
                (string) $claimed->lockedUntil
            ));
        } else {
            $updated = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET status = %s, locked_until = NULL, last_error = %s, run_after = %s, updated_at = %s
                WHERE _id = %s AND status = %s AND locked_until = %s',
                $table,
                $status,
                $error,
                $runAfter ?? $claimed->runAfter,
                $now,
                $claimed->id,
                JobStatus::RUNNING,
                (string) $claimed->lockedUntil
            ));
        }
        $this->failOn($updated, $table, 'update');

        return 1 === $updated;
    }

    /**
     * Fails running jobs whose claim expired on their last attempt (their runner died and no attempt is left), so
     * they do not stay `running` forever. Returns how many.
     *
     * @throws DatabaseError
     */
    public function failAbandoned(string $now, string $error): int
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $failed = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET status = %s, locked_until = NULL, last_error = %s, updated_at = %s
                WHERE status = %s AND locked_until < %s AND attempts >= max_attempts',
                $table,
                JobStatus::FAILED,
                $error,
                $now,
                JobStatus::RUNNING,
                $now
            )
        );
        $this->failOn($failed, $table, 'update');

        return (int) $failed;
    }

    /**
     * Deletes up to `$limit` finished jobs (`success` or `failed`) last updated before `$before`; returns how many.
     *
     * @throws DatabaseError
     */
    public function deleteFinishedBefore(string $before, int $limit): int
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE status IN (%s, %s) AND updated_at < %s LIMIT %d',
                $table,
                JobStatus::SUCCESS,
                JobStatus::FAILED,
                $before,
                max(1, $limit)
            )
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * The jobs due at `$now` and still waiting for their first run (stage 10, the queue's backlog): how many, and the
     * time the oldest of them was due (null when none waits). One statement on the `status_run_after` index.
     *
     * @return array{due: int, oldest: ?string}
     * @throws DatabaseError
     */
    public function backlog(string $now): array
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS due, MIN(run_after) AS oldest FROM %i WHERE status = %s AND run_after <= %s',
                $table,
                JobStatus::PENDING,
                $now
            ),
            ARRAY_A
        );
        $this->failOn(true, $table, 'read from');
        $oldest = is_array($row) ? ($row['oldest'] ?? null) : null;

        return [
            'due' => is_array($row) ? (int) ($row['due'] ?? 0) : 0,
            'oldest' => is_string($oldest) ? $oldest : null,
        ];
    }

    /**
     * How long the jobs started in `[$from, $until)` waited after their time (stage 10): how many, their summed and
     * their longest wait in seconds. One statement on the `started_at` index.
     *
     * @return array{jobs: int, total: int, longest: int}
     * @throws DatabaseError
     */
    public function waits(string $from, string $until): array
    {
        $table = $this->table(TableRegistry::JOBS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS jobs,
                COALESCE(SUM(GREATEST(0, TIMESTAMPDIFF(SECOND, run_after, started_at))), 0) AS total,
                COALESCE(MAX(GREATEST(0, TIMESTAMPDIFF(SECOND, run_after, started_at))), 0) AS longest
                FROM %i WHERE started_at >= %s AND started_at < %s',
                $table,
                $from,
                $until
            ),
            ARRAY_A
        );
        $this->failOn(true, $table, 'read from');

        return [
            'jobs' => is_array($row) ? (int) ($row['jobs'] ?? 0) : 0,
            'total' => is_array($row) ? (int) ($row['total'] ?? 0) : 0,
            'longest' => is_array($row) ? (int) ($row['longest'] ?? 0) : 0,
        ];
    }
}
// phpcs:enable
