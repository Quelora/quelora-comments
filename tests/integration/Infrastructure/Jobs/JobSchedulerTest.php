<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Plugin;
use WP_UnitTestCase;

/**
 * Covers the WP-Cron side through the hooks the plugin file registers: the one-minute recurrence, the events
 * scheduled on activation and removed on deactivation, and the daily purge going through the queue.
 */
final class JobSchedulerTest extends WP_UnitTestCase
{
    public function test_the_one_minute_recurrence_exists(): void
    {
        $schedules = wp_get_schedules();

        $this->assertArrayHasKey(JobScheduler::EVERY_MINUTE, $schedules);
        $this->assertSame(60, $schedules[JobScheduler::EVERY_MINUTE]['interval']);
    }

    public function test_activation_schedules_and_deactivation_unschedules_the_events(): void
    {
        $this->deactivate();
        $this->assertFalse(wp_next_scheduled(JobScheduler::RUN_HOOK));
        $this->assertFalse(wp_next_scheduled(JobScheduler::PURGE_HOOK));

        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);

        $this->assertSame(JobScheduler::EVERY_MINUTE, wp_get_schedule(JobScheduler::RUN_HOOK));
        $this->assertSame('daily', wp_get_schedule(JobScheduler::PURGE_HOOK));

        $this->deactivate();
        $this->assertFalse(wp_next_scheduled(JobScheduler::RUN_HOOK));
        $this->assertFalse(wp_next_scheduled(JobScheduler::PURGE_HOOK));
    }

    public function test_scheduling_again_adds_no_duplicate_events(): void
    {
        global $wpdb;
        $this->deactivate();
        $plugin = Plugin::create(QUELORA_COMMENTS_FILE, $wpdb);

        $plugin->activate();
        $plugin->activate();

        $events = 0;
        foreach (_get_cron_array() as $hooks) {
            $events += count($hooks[JobScheduler::RUN_HOOK] ?? []) + count($hooks[JobScheduler::PURGE_HOOK] ?? []);
        }
        $this->assertSame(2, $events);
        $this->deactivate();
    }

    public function test_the_daily_event_queues_one_purge_that_the_runner_executes(): void
    {
        do_action(JobScheduler::PURGE_HOOK);
        do_action(JobScheduler::PURGE_HOOK);

        $this->assertSame([JobStatus::PENDING], $this->purgeStatuses());

        do_action(JobScheduler::RUN_HOOK);

        $this->assertSame([JobStatus::SUCCESS], $this->purgeStatuses());
    }

    /**
     * Statuses of the stored purge jobs.
     *
     * @return list<string>
     */
    private function purgeStatuses(): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'quelora_jobs';

        return $wpdb->get_col($wpdb->prepare('SELECT status FROM %i WHERE type = %s', $table, ActivityPurgeJob::TYPE));
    }

    private function deactivate(): void
    {
        do_action('deactivate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);
    }
}
