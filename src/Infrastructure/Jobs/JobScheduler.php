<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Extensions\ExtensionJob;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\HookGuard;

/**
 * The WP-Cron side of the queue (decision D50: named recurrences, no cron expressions): the runner every minute,
 * and the daily event that enqueues the activity purge, so the purge gets the queue's budget, retries and record.
 *
 * Events are scheduled on activation and checked on `init`, which also covers the sites of a network activation,
 * where WordPress runs the activation hook for one site only. Deactivation unschedules both. The purge's event exists
 * only while its switch is on (JobSwitches, the jobs screen).
 *
 * The recurring job types of the enabled extensions (ExtensionJob) get an event of their own, named after the type
 * (RECURRING_HOOK_PREFIX), that queues them at their recurrence while their switch is on, as the purge's does. An
 * event of this kind that no enabled extension declares any more (the extension was turned off or removed) is cleared
 * at the next schedule check.
 */
final class JobScheduler
{
    /** Cron hook of the queue runner. */
    public const RUN_HOOK = 'quelora_comments_run_jobs';

    /** Cron hook of the daily activity purge. */
    public const PURGE_HOOK = 'quelora_comments_purge_activities';

    /** Name of the one-minute recurrence WordPress lacks. */
    public const EVERY_MINUTE = 'quelora_comments_every_minute';

    /** Cron hooks of the extensions' recurring jobs: this prefix and the job type. */
    public const RECURRING_HOOK_PREFIX = 'quelora_comments_job_';

    /**
     * @param JobRunner   $runner   Runs due jobs.
     * @param JobQueue    $queue    Receives the purge.
     * @param HookGuard   $guard    Reports database failures instead of breaking the cron request.
     * @param JobSwitches $switches Which jobs of the jobs screen run on their own.
     * @param ExtensionPoints|null $extensions The enabled extensions' job types; null for none.
     */
    public function __construct(
        private JobRunner $runner,
        private JobQueue $queue,
        private HookGuard $guard,
        private JobSwitches $switches,
        private ?ExtensionPoints $extensions = null
    ) {
    }

    /**
     * `cron_schedules`: adds the one-minute recurrence.
     *
     * @param mixed $schedules Recurrences by name.
     * @return mixed The recurrences, with this one added when the value is an array.
     */
    public function addSchedule(mixed $schedules): mixed
    {
        if (!is_array($schedules)) {
            return $schedules;
        }
        $schedules[self::EVERY_MINUTE] = [
            'interval' => MINUTE_IN_SECONDS,
            'display' => __('Every minute (Quelora Comments tasks)', 'quelora-comments'),
        ];

        return $schedules;
    }

    /**
     * Schedules the events that are missing and removes the purge's while it is switched off (activation, `init`,
     * the jobs screen). Reads only the autoloaded options when nothing changed, so a page view writes nothing.
     */
    public function schedule(): void
    {
        if (false === wp_next_scheduled(self::RUN_HOOK)) {
            wp_schedule_event(time(), self::EVERY_MINUTE, self::RUN_HOOK);
        }
        $purge = wp_next_scheduled(self::PURGE_HOOK);
        if (!$this->switches->isEnabled(ActivityPurgeJob::TYPE)) {
            if (false !== $purge) {
                wp_clear_scheduled_hook(self::PURGE_HOOK);
            }
        } elseif (false === $purge) {
            wp_schedule_event(time(), 'daily', self::PURGE_HOOK);
        }
        $this->scheduleRecurring();
    }

    /**
     * The extensions' recurring jobs: their events while their switch is on, none otherwise, and none left behind by
     * an extension that no longer declares them. Reads only the autoloaded cron option when nothing changed.
     */
    private function scheduleRecurring(): void
    {
        $wanted = [];
        foreach ($this->recurring() as $job) {
            if (!$this->switches->isEnabled($job->type)) {
                continue;
            }
            $hook = $job->hook();
            $wanted[$hook] = true;
            if (false === wp_next_scheduled($hook)) {
                wp_schedule_event(time(), (string) $job->recurrence, $hook);
            }
        }
        foreach (self::recurringHooks() as $hook) {
            if (!isset($wanted[$hook])) {
                wp_clear_scheduled_hook($hook);
            }
        }
    }

    /**
     * The cron callback of an extension's recurring job: queues one run, unless one is still waiting, the job is
     * switched off or its due check finds no work (a check that fails counts as no work, and is logged).
     *
     * @param string $type The job type.
     */
    public function enqueueRecurring(string $type): void
    {
        if ($this->guard->otherSite() || !$this->switches->isEnabled($type)) {
            return;
        }
        $due = null;
        foreach ($this->recurring() as $job) {
            if ($type === $job->type) {
                $due = $job->due;
            }
        }
        $points = $this->extensions;
        $this->guard->run(self::RECURRING_HOOK_PREFIX . $type, function () use ($type, $due, $points): void {
            if (null !== $due && null !== $points && true !== $points->guard($type, 'due check', $due, false)) {
                return;
            }
            $this->queue->enqueueOnce($type);
        });
    }

    /**
     * Hooks the cron callbacks of the enabled extensions' recurring jobs (`plugins_loaded`, once the extensions
     * registered their points).
     */
    public function hookRecurring(): void
    {
        foreach ($this->recurring() as $job) {
            $type = $job->type;
            add_action($job->hook(), function () use ($type): void {
                $this->enqueueRecurring($type);
            });
        }
    }

    /**
     * The recurring job types of the enabled extensions.
     *
     * @return list<ExtensionJob>
     */
    public function recurring(): array
    {
        $jobs = null === $this->extensions ? [] : $this->extensions->jobs();

        return array_values(array_filter($jobs, static fn (ExtensionJob $job): bool => null !== $job->recurrence));
    }

    /**
     * The extensions' recurring job hooks that have an event, whoever declared them.
     *
     * @return list<string>
     */
    private static function recurringHooks(): array
    {
        $hooks = [];
        foreach (_get_cron_array() as $events) {
            foreach (array_keys($events) as $hook) {
                if (str_starts_with($hook, self::RECURRING_HOOK_PREFIX)) {
                    $hooks[$hook] = true;
                }
            }
        }

        return array_keys($hooks);
    }

    /**
     * Asks WP-Cron to run the queue at its next spawn instead of within the minute (a job run by hand, J4). The
     * event's argument is the job's id: WordPress drops an event identical to one due within ten minutes, and the
     * runner ignores it.
     *
     * @param string $jobId The queued job.
     */
    public function runSoon(string $jobId): void
    {
        wp_schedule_single_event(time(), self::RUN_HOOK, [$jobId]);
    }

    /**
     * Removes both events (deactivation). Queued jobs stay in the table and run after a reactivation.
     */
    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::RUN_HOOK);
        wp_clear_scheduled_hook(self::PURGE_HOOK);
        self::clearRecurring();
    }

    /**
     * Removes the events of the extensions' recurring jobs (deactivation, uninstall).
     */
    public static function clearRecurring(): void
    {
        foreach (self::recurringHooks() as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    /**
     * The runner's cron callback.
     */
    public function runQueue(): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $this->guard->run(self::RUN_HOOK, fn () => $this->runner->run());
    }

    /**
     * The daily cron callback: queues one purge, unless one is still waiting or the purge is switched off (an event
     * that was already due when it was).
     */
    public function enqueuePurge(): void
    {
        if ($this->guard->otherSite() || !$this->switches->isEnabled(ActivityPurgeJob::TYPE)) {
            return;
        }
        $this->guard->run(self::PURGE_HOOK, fn () => $this->queue->enqueueOnce(ActivityPurgeJob::TYPE));
    }
}
