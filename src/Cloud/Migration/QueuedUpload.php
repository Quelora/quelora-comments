<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;

/**
 * The upload's jobs on the site's queue (PackageUploadJob).
 */
final class QueuedUpload implements MigrationUpload
{
    /**
     * @param JobQueue      $queue     Receives the jobs.
     * @param JobScheduler  $scheduler Runs the queue soon.
     * @param JobRepository $jobs      The jobs' state.
     * @param JobLogQuery   $runs      The last job's error.
     */
    public function __construct(
        private JobQueue $queue,
        private JobScheduler $scheduler,
        private JobRepository $jobs,
        private JobLogQuery $runs
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function queue(string $migrationId): void
    {
        $this->scheduler->runSoon(
            $this->queue->enqueue(PackageUploadJob::TYPE, PackageUploadJob::payload($migrationId))
        );
    }

    /**
     * {@inheritDoc}
     */
    public function running(): bool
    {
        $counts = $this->jobs->countByStatus(PackageUploadJob::TYPE);

        return $counts[JobStatus::PENDING] + $counts[JobStatus::RUNNING] > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function lastError(): ?string
    {
        $last = $this->runs->latest(PackageUploadJob::TYPE);
        $error = null !== $last && JobStatus::SUCCESS !== $last->status ? (string) $last->lastError : '';

        return '' === $error ? null : $error;
    }
}
