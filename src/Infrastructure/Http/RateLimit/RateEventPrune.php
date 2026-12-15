<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Jobs\Deadline;

/**
 * The hourly WP-Cron event that keeps the rate events table small (decision D88): it deletes the windows that
 * started before the longest limiter window, which no limiter reads any more, in batches until a batch comes back
 * short or the run's budget is spent; the next run goes on from there. The comment list reads per address (decision
 * D140) are personal data kept for a "top readers" view: their rows are deleted once older than the read retention,
 * 24 hours unless the `quelora_comments_read_counts_retention` filter changes it (1 hour to 7 days).
 *
 * Like the job queue's events (JobScheduler), it is scheduled on activation and checked on `init`, which covers the
 * sites of a network activation, and unscheduled on deactivation and uninstall. It runs whatever the object cache:
 * a site that gained a persistent one keeps no stale rows.
 */
final class RateEventPrune
{
    /** Cron hook of the prune. */
    public const HOOK = 'quelora_comments_prune_rate_events';

    /** Rows deleted per statement. */
    private const BATCH = 1000;

    /** The filter of the read counts' retention, in seconds. */
    public const RETENTION_FILTER = 'quelora_comments_read_counts_retention';

    /** Default retention of the read counts: 24 hours. */
    public const READ_RETENTION = 86400;

    /** Shortest retention: the hourly read limit needs the last hour. */
    public const MIN_READ_RETENTION = 3600;

    /** Longest retention: 7 days. */
    public const MAX_READ_RETENTION = 604800;

    /** Longest run, in milliseconds. */
    private const BUDGET_MS = 20000;

    /**
     * @param RateEventRepository $events The table.
     * @param Clock               $clock  Decides the cut-off and the budget.
     * @param HookGuard           $guard  Reports database failures instead of breaking the cron request.
     * @param int                 $batch  Rows deleted per statement.
     */
    public function __construct(
        private RateEventRepository $events,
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
        $this->guard->run(self::HOOK, fn () => $this->prune());
    }

    /**
     * Deletes the rows of windows older than the longest limiter window, then the read counts older than their
     * retention; returns how many rows.
     *
     * @throws DatabaseError
     */
    public function prune(): int
    {
        $now = intdiv($this->clock->milliseconds(), 1000);
        $deadline = Deadline::in($this->clock, self::BUDGET_MS);
        $total = 0;
        $passes = [[false, $now - Limiter::longestWindow()], [true, $now - self::readRetention()]];
        foreach ($passes as [$reads, $before]) {
            do {
                $deleted = $this->events->deleteBefore($before, $this->batch, $reads);
                $total += $deleted;
            } while ($deleted >= $this->batch && !$deadline->passed());
        }

        return $total;
    }

    /**
     * How long the read counts are kept, in seconds: the filter's value within the bounds, else the default.
     */
    public static function readRetention(): int
    {
        $seconds = self::filteredRetention();
        if (!is_int($seconds)) {
            return self::READ_RETENTION;
        }

        return max(self::MIN_READ_RETENTION, min(self::MAX_READ_RETENTION, $seconds));
    }

    /**
     * The filter's value, which may be anything a callback returns.
     */
    private static function filteredRetention(): mixed
    {
        /**
         * Filters how long the comment list reads per address are kept, in seconds (1 hour to 7 days).
         *
         * @param int $seconds Default 86400 (24 hours).
         */
        return apply_filters(self::RETENTION_FILTER, self::READ_RETENTION);
    }
}
