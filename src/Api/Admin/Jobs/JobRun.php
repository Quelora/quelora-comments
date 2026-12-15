<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Jobs;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Jobs\JobRecord;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;

/**
 * A started job of the queue as a run of the jobs screen's log (specs/admin-api.md J1 `lastLog`, J2 `JobLog`).
 *
 * - `status`: `running`, `success` or `failed`; a job waiting for a retry shows its failed attempt.
 * - `startedAt`: when the last attempt started; `completedAt` when it ended (null while running); `durationMs` the
 *   difference. Jobs started before migration 4 have no start, hence no duration.
 * - `metadata`: the attempts, and `manual` for a job run by hand (J4).
 * - `bullJobId`: the id J4 answered for a job run by hand, the queue's `_id` otherwise.
 */
final class JobRun
{
    /** The status filter values of J2 (both vocabularies, D10) and the stored statuses each one selects. */
    public const FILTERS = [
        JobStatus::SUCCESS => [JobStatus::SUCCESS],
        'completed' => [JobStatus::SUCCESS],
        JobStatus::FAILED => [JobStatus::FAILED, JobStatus::PENDING],
        JobStatus::RUNNING => [JobStatus::RUNNING],
        'active' => [JobStatus::RUNNING],
    ];

    /**
     * J1 `lastLog`.
     *
     * @return array{status: string, startedAt: string|null, completedAt: string|null, durationMs: int|null,
     *               error: array{message: string, stack: string}|null}
     */
    public static function summary(JobRecord $job): array
    {
        $times = self::times($job);

        return ['status' => self::status($job)] + $times + ['error' => self::error($job)];
    }

    /**
     * J2 `JobLog`.
     *
     * @param JobCatalog $catalog The jobs of the screen, for the run's queue.
     * @return array<string, mixed>
     */
    public static function log(JobRecord $job, JobCatalog $catalog): array
    {
        $jobId = $job->payload['jobId'] ?? null;
        $metadata = ['attempts' => $job->attempts];
        if (true === ($job->payload['manual'] ?? null)) {
            $metadata['manual'] = true;
        }
        $log = [
            '_id' => $job->id,
            'jobName' => $job->type,
            'queueName' => $catalog->queueOf($job->type),
            'cid' => AdminCid::LOCAL,
            'bullJobId' => is_string($jobId) ? $jobId : $job->id,
            'status' => self::status($job),
        ] + self::times($job);
        $error = self::error($job);
        if (null !== $error) {
            $log['error'] = $error;
        }

        return $log + [
            'metadata' => (object) $metadata,
            'createdAt' => ApiDate::fromSql($job->createdAt),
            'updatedAt' => ApiDate::fromSql($job->updatedAt),
        ];
    }

    /**
     * The run's status in the screen's vocabulary.
     */
    private static function status(JobRecord $job): string
    {
        return JobStatus::PENDING === $job->status ? JobStatus::FAILED : $job->status;
    }

    /**
     * `startedAt`, `completedAt` and `durationMs`.
     *
     * @return array{startedAt: string|null, completedAt: string|null, durationMs: int|null}
     */
    private static function times(JobRecord $job): array
    {
        $completed = JobStatus::RUNNING === $job->status ? null : $job->updatedAt;
        $duration = null === $job->startedAt || null === $completed
            ? null
            : max(0, SqlDateTime::toMilliseconds($completed) - SqlDateTime::toMilliseconds($job->startedAt));

        return [
            'startedAt' => null === $job->startedAt ? null : ApiDate::fromSql($job->startedAt),
            'completedAt' => null === $completed ? null : ApiDate::fromSql($completed),
            'durationMs' => $duration,
        ];
    }

    /**
     * The last attempt's error, or null. The queue keeps no stack trace (no paths reach the browser).
     *
     * @return array{message: string, stack: string}|null
     */
    private static function error(JobRecord $job): ?array
    {
        if (JobStatus::SUCCESS === $job->status || null === $job->lastError || '' === $job->lastError) {
            return null;
        }

        return ['message' => $job->lastError, 'stack' => ''];
    }
}
