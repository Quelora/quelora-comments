<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Api\Admin\Jobs\JobCatalog;
use Quelora\Comments\Extensions\ExtensionHooks;
use Quelora\Comments\Extensions\ExtensionJob;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Plugin;
use Quelora\Comments\Tests\Integration\Infrastructure\Jobs\JobTestCase;

/**
 * The job types of extensions (specs/gamification.md §11.1 item 4): registered in the queue while the extension is
 * on, a recurring one queued by a WP-Cron event of its own that the jobs screen can switch off and that goes when
 * the extension does, and both listed on the jobs screen.
 */
final class ExtensionJobsTest extends JobTestCase
{
    private const TALLY = 'recorder.tally';

    private const ONCE = 'recorder.once';

    private const HOOK = 'quelora_comments_job_recorder.tally';

    private ExtensionPoints $points;

    /** @var list<string> */
    private array $ran = [];

    public function set_up(): void
    {
        parent::set_up();
        delete_option(OptionNames::JOBS);
        JobScheduler::clearRecurring();
        $this->points = new ExtensionPoints(static function (): void {
        }, $this->registry);
        (new ExtensionHooks($this->points, 'recorder'))->job(
            self::TALLY,
            self::handler(function (): void {
                $this->ran[] = self::TALLY;
            }),
            2,
            ExtensionJob::HOURLY
        );
        (new ExtensionHooks($this->points, 'recorder'))->job(
            self::ONCE,
            self::handler(function (): void {
                $this->ran[] = self::ONCE;
            })
        );
    }

    public function tear_down(): void
    {
        JobScheduler::clearRecurring();
        parent::tear_down();
    }

    public function test_the_queue_runs_an_extension_job(): void
    {
        $this->queue()->enqueue(self::ONCE);

        $this->runner()->run();

        $this->assertSame([self::ONCE], $this->ran);
        $this->assertSame(2, $this->registry->maxAttempts(self::TALLY));
    }

    public function test_a_recurring_job_gets_its_own_event_which_queues_it_once(): void
    {
        $scheduler = $this->scheduler($this->points);

        $scheduler->schedule();
        $scheduler->schedule();
        $scheduler->hookRecurring();
        do_action(self::HOOK);
        do_action(self::HOOK);

        $this->assertSame('hourly', wp_get_schedule(self::HOOK));
        $this->assertSame(1, $this->events(self::HOOK));
        $this->assertSame([JobStatus::PENDING], $this->statuses(self::TALLY));
        $this->assertFalse(wp_next_scheduled('quelora_comments_job_' . self::ONCE), 'A job on demand has no event.');

        $this->runner()->run();
        $this->assertSame([self::TALLY], $this->ran);
    }

    public function test_a_due_check_keeps_an_idle_run_from_writing_a_job(): void
    {
        $pending = false;
        (new ExtensionHooks($this->points, 'recorder'))->job(
            'recorder.drain',
            self::handler(static function (): void {
            }),
            3,
            ExtensionJob::EVERY_MINUTE,
            static function () use (&$pending): bool {
                return $pending;
            }
        );
        $scheduler = $this->scheduler($this->points);

        $scheduler->enqueueRecurring('recorder.drain');
        $this->assertSame([], $this->statuses('recorder.drain'), 'Nothing to do: no job row.');
        $pending = true;
        $scheduler->enqueueRecurring('recorder.drain');

        $this->assertSame([JobStatus::PENDING], $this->statuses('recorder.drain'));
        $this->assertSame(JobScheduler::EVERY_MINUTE, $this->points->jobs()[2]->recurrence);
    }

    public function test_switching_a_recurring_job_off_removes_its_event_and_stops_queueing(): void
    {
        $scheduler = $this->scheduler($this->points);
        $scheduler->schedule();

        (new JobSwitches(new WordPressOptionStore()))->setEnabled(self::TALLY, false);
        $scheduler->schedule();
        $scheduler->enqueueRecurring(self::TALLY);

        $this->assertFalse(wp_next_scheduled(self::HOOK));
        $this->assertSame([], $this->statuses(self::TALLY));
    }

    public function test_the_event_of_an_extension_no_longer_on_is_cleared(): void
    {
        $this->scheduler($this->points)->schedule();

        // The next request: the extension is off, so it registered nothing.
        $this->scheduler(new ExtensionPoints(static function (): void {
        }))->schedule();

        $this->assertFalse(wp_next_scheduled(self::HOOK));
        $this->assertNotFalse(wp_next_scheduled(JobScheduler::RUN_HOOK));
    }

    public function test_uninstall_and_deactivation_clear_the_events(): void
    {
        $scheduler = $this->scheduler($this->points);
        $scheduler->schedule();

        Plugin::clearScheduledEvents();

        $this->assertFalse(wp_next_scheduled(self::HOOK));
        $scheduler->schedule();
        $scheduler->unschedule();
        $this->assertFalse(wp_next_scheduled(self::HOOK));
    }

    public function test_the_jobs_screen_lists_the_extension_jobs_after_the_plugins(): void
    {
        $catalog = new JobCatalog($this->points);
        $jobs = $catalog->jobs();

        $this->assertSame(
            [
                'activity-purge',
                'posts-backfill',
                'comments-import',
                'cloud-export',
                'cloud-import',
                self::TALLY,
                self::ONCE,
            ],
            array_keys($jobs)
        );
        $this->assertSame(self::HOOK, $jobs[self::TALLY]->queueName);
        $this->assertSame('hourly', $jobs[self::TALLY]->schedule);
        $this->assertFalse($jobs[self::TALLY]->readOnly);
        $this->assertSame(JobScheduler::RUN_HOOK, $jobs[self::ONCE]->queueName);
        $this->assertTrue($jobs[self::ONCE]->readOnly);
        $this->assertSame(self::HOOK, $catalog->queueOf(self::TALLY));
        $this->assertSame(array_keys((new JobCatalog())->jobs()), array_slice(array_keys($jobs), 0, 5));
    }

    private function scheduler(ExtensionPoints $points): JobScheduler
    {
        return new JobScheduler(
            $this->runner(),
            $this->queue(),
            new HookGuard(static function (): void {
            }, static fn (): bool => false),
            new JobSwitches(new WordPressOptionStore()),
            $points
        );
    }

    private function events(string $hook): int
    {
        $count = 0;
        foreach (_get_cron_array() as $hooks) {
            $count += count($hooks[$hook] ?? []);
        }

        return $count;
    }

    /**
     * @return list<string>
     */
    private function statuses(string $type): array
    {
        $wpdb = $this->db();

        return $wpdb->get_col($wpdb->prepare(
            'SELECT status FROM %i WHERE type = %s',
            $this->tables->name(TableRegistry::JOBS),
            $type
        ));
    }
}
