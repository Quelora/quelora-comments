<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Usage;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;

/**
 * The hourly WP-Cron event of the usage table (specs/usage-capacity.md §3.2, §3.4): it reads the job queue's backlog
 * (jobs due and waiting) and how long the jobs started in the last hour waited after their time, and deletes the
 * hours older than the retention (90 days) in batches until a batch comes back short or the run's budget is spent.
 *
 * Like the rate events prune, it is scheduled on activation and checked on `init`, which covers the sites of a network
 * activation, and unscheduled on deactivation and uninstall. It runs in every mode: the queue is local in cloud mode
 * too (decision D103).
 */
final class UsageHourly
{
    /** Cron hook of the event. */
    public const HOOK = 'quelora_comments_usage_hourly';

    /** Days of usage kept. */
    public const RETENTION_DAYS = 90;

    /** Rows deleted per statement. */
    private const BATCH = 1000;

    /** Longest purge, in milliseconds. */
    private const BUDGET_MS = 10000;

    /**
     * @param UsageRepository $usage The usage table.
     * @param JobRepository   $jobs  The job queue.
     * @param Clock           $clock The current time.
     * @param HookGuard       $guard Reports database failures instead of breaking the cron request.
     * @param int             $batch Rows deleted per statement.
     */
    public function __construct(
        private UsageRepository $usage,
        private JobRepository $jobs,
        private Clock $clock,
        private HookGuard $guard,
        private int $batch = self::BATCH
    ) {
    }

    /**
     * Schedules the hourly event when it is missing (activation, `init`). Reads only the autoloaded cron option when
     * it is there, so a page view writes nothing.
     */
    public function schedule(): void
    {
        if (false === wp_next_scheduled(self::HOOK)) {
            wp_schedule_event(time(), 'hourly', self::HOOK);
        }
    }

    /**
     * Removes the event (deactivation, uninstall).
     */
    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    /**
     * The cron callback.
     */
    public function run(): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $this->guard->run(self::HOOK, function (): void {
            $this->record();
            $this->purge();
        });
    }

    /**
     * Records the queue's backlog and the waits of the last hour in the current hour's rows.
     *
     * @throws DatabaseError
     */
    public function record(): void
    {
        $milliseconds = $this->clock->milliseconds();
        $now = SqlDateTime::fromMilliseconds($milliseconds);
        $backlog = $this->jobs->backlog($now);
        $waits = $this->jobs->waits(SqlDateTime::fromMilliseconds($milliseconds - 3600000), $now);
        $seconds = intdiv($milliseconds, 1000);
        $this->usage->add(intdiv($seconds, 3600) * 3600, [
            new UsageDelta(UsageMetric::JOBS_BACKLOG, samples: 1, units: $backlog['due'], peak: $backlog['due']),
            new UsageDelta(
                UsageMetric::JOBS_LATENESS,
                samples: $waits['jobs'],
                units: $waits['total'],
                peak: $waits['longest']
            ),
        ]);
    }

    /**
     * Deletes the rows of the hours older than the retention; returns how many.
     *
     * @throws DatabaseError
     */
    public function purge(): int
    {
        $before = intdiv($this->clock->milliseconds(), 1000) - self::RETENTION_DAYS * 86400;
        $deadline = Deadline::in($this->clock, self::BUDGET_MS);
        $total = 0;
        do {
            $deleted = $this->usage->deleteBefore($before, $this->batch);
            $total += $deleted;
        } while ($deleted >= $this->batch && !$deadline->passed());

        return $total;
    }
}
