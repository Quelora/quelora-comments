<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Throwable;

/**
 * Runs due jobs within a time budget (docs/architecture.md: about 20 seconds per run), one at a time.
 *
 * Several runners may overlap (WP-Cron can start the same event twice, and a slow run can outlast the minute); the
 * repository's claim makes each job run in one of them only. A runner that dies leaves its job `running` until its
 * lease expires; the next run then takes it over, or fails it when no attempt is left.
 */
final class JobRunner
{
    /**
     * Default time budget of one run.
     */
    public const BUDGET_MS = 20_000;

    /**
     * How long a claim lasts. Far above the budget, so a job that respects its deadline is never taken over while
     * running; short enough that the job of a crashed runner is retried within minutes.
     */
    public const LEASE_MS = 300_000;

    /**
     * Finished jobs are kept this long for the admin's task screen (the original job log's retention), then deleted.
     */
    public const KEEP_FINISHED_MS = 604_800_000;

    /**
     * Candidates read per claim attempt; more than one, so a runner skips jobs another runner just took.
     */
    private const CANDIDATES = 10;

    /**
     * Finished jobs deleted per run, a bound on the extra work.
     */
    private const PRUNE_LIMIT = 100;

    /**
     * Longest `last_error` kept, in characters.
     */
    private const ERROR_LENGTH = 1000;

    /**
     * @param JobRepository $jobs     Queue storage.
     * @param JobRegistry   $registry Handlers by type.
     * @param Clock         $clock    Time source for the budget and the stored dates.
     * @param int           $budgetMs Time budget of one run.
     */
    public function __construct(
        private JobRepository $jobs,
        private JobRegistry $registry,
        private Clock $clock,
        private int $budgetMs = self::BUDGET_MS
    ) {
    }

    /**
     * Runs due jobs until none is left or the budget is spent; returns how many ran. A job started before the
     * deadline runs to its end (handlers that loop check the deadline themselves); none starts after it.
     *
     * @throws DatabaseError When the queue itself cannot be read or written.
     */
    public function run(): int
    {
        $deadline = Deadline::in($this->clock, $this->budgetMs);
        $this->jobs->failAbandoned($this->now(), 'The job did not finish before its lock expired.');

        $ran = 0;
        while (!$deadline->passed()) {
            $job = $this->claimNext();
            if (null === $job) {
                break;
            }
            $this->execute($job, $deadline);
            ++$ran;
        }

        $this->jobs->deleteFinishedBefore(
            SqlDateTime::fromMilliseconds($this->clock->milliseconds() - self::KEEP_FINISHED_MS),
            self::PRUNE_LIMIT
        );

        return $ran;
    }

    /**
     * Claims the oldest due job no other runner holds, of a type that is not paused (asked again before each claim: a
     * job of this run may have paused its type).
     *
     * @throws DatabaseError
     */
    private function claimNext(): ?JobRecord
    {
        $now = $this->clock->milliseconds();
        $nowSql = SqlDateTime::fromMilliseconds($now);
        foreach ($this->jobs->dueIds($nowSql, self::CANDIDATES, $this->registry->pausedTypes()) as $id) {
            $job = $this->jobs->claim($id, $nowSql, SqlDateTime::fromMilliseconds($now + self::LEASE_MS));
            if (null !== $job) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Runs one claimed job and records the outcome.
     *
     * @throws DatabaseError
     */
    private function execute(JobRecord $job, Deadline $deadline): void
    {
        $handler = $this->registry->handler($job->type);
        if (null === $handler) {
            $this->jobs->release($job, JobStatus::FAILED, $this->now(), 'No handler is registered for this type.');
            return;
        }

        try {
            $handler->handle($job->payload, $deadline);
        } catch (Throwable $failure) {
            // Any throwable, errors included: a job must never stay `running` because its handler had a bug.
            $this->recordFailure($job, $failure);
            return;
        }
        $this->jobs->release($job, JobStatus::SUCCESS, $this->now(), null);
    }

    /**
     * Schedules a retry with backoff, or fails the job when its attempts are spent. A RetryLater failure waits at
     * least the delay it names.
     *
     * @throws DatabaseError
     */
    private function recordFailure(JobRecord $job, Throwable $failure): void
    {
        $cause = $failure instanceof RetryLater ? ($failure->getPrevious() ?? $failure) : $failure;
        $error = mb_substr(get_class($cause) . ': ' . $cause->getMessage(), 0, self::ERROR_LENGTH, 'UTF-8');
        if ($job->attempts >= $job->maxAttempts) {
            $this->jobs->release($job, JobStatus::FAILED, $this->now(), $error);
            return;
        }
        $delay = Backoff::delayMs($job->attempts);
        if ($failure instanceof RetryLater) {
            $delay = max($delay, min($failure->delayMs, RetryLater::MAX_MS));
        }
        $runAfter = SqlDateTime::fromMilliseconds($this->clock->milliseconds() + $delay);
        $this->jobs->release($job, JobStatus::PENDING, $this->now(), $error, $runAfter);
    }

    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }
}
