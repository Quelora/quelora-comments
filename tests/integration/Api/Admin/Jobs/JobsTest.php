<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Jobs;

use Quelora\Comments\Api\Admin\Jobs\JobsController;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;

/**
 * The jobs screen's behaviour (specs/admin-api.md J1–J4): the switch and the purge's WP-Cron event, runs by hand
 * through the queue, and the log.
 */
final class JobsTest extends JobsTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->logIn('administrator');
    }

    public function test_switching_the_purge_off_removes_its_event_until_it_is_switched_on(): void
    {
        $off = $this->call('PATCH', '/jobs/' . ActivityPurgeJob::TYPE, ['enabled' => false]);

        $this->assertSame(
            ['success' => true, 'job' => ['key' => ActivityPurgeJob::TYPE, 'enabled' => false]],
            $off->get_data()
        );
        $this->assertFalse(wp_next_scheduled(JobScheduler::PURGE_HOOK));
        $this->assertSame([ActivityPurgeJob::TYPE => ['enabled' => false]], get_option(OptionNames::JOBS));
        $this->assertFalse($this->job(ActivityPurgeJob::TYPE)['enabled']);
        $this->assertSame(JobScheduler::EVERY_MINUTE, wp_get_schedule(JobScheduler::RUN_HOOK));

        // Activation and `init` keep it off; a daily event that was already due queues nothing.
        do_action('activate_' . plugin_basename(QUELORA_COMMENTS_FILE), false);
        $this->assertFalse(wp_next_scheduled(JobScheduler::PURGE_HOOK));
        do_action(JobScheduler::PURGE_HOOK);
        $this->assertSame([], $this->queued(ActivityPurgeJob::TYPE));

        $on = $this->call('PATCH', '/jobs/' . ActivityPurgeJob::TYPE, ['enabled' => true]);

        $this->assertTrue($on->get_data()['job']['enabled']);
        $this->assertSame('daily', wp_get_schedule(JobScheduler::PURGE_HOOK));
        $this->assertSame([], get_option(OptionNames::JOBS));
        $this->assertTrue($this->job(ActivityPurgeJob::TYPE)['enabled']);
    }

    public function test_an_update_without_enabled_changes_nothing(): void
    {
        $response = $this->call('PATCH', '/jobs/' . ActivityPurgeJob::TYPE, []);

        $this->assertSame(
            ['success' => true, 'job' => ['key' => ActivityPurgeJob::TYPE, 'enabled' => true]],
            $response->get_data()
        );
        $this->assertFalse(get_option(OptionNames::JOBS));
        $this->assertSame('daily', wp_get_schedule(JobScheduler::PURGE_HOOK));
    }

    public function test_invalid_updates_are_refused(): void
    {
        $cases = [
            [PostBackfillJob::TYPE, ['enabled' => false], 400, 'Unknown or read-only job: posts-backfill'],
            [ActivityPurgeJob::TYPE, ['cronExpression' => '0 * * * *'], 403, JobsController::CRON_REFUSED],
            [ActivityPurgeJob::TYPE, ['enabled' => 'no'], 400, 'enabled must be true or false'],
            [ActivityPurgeJob::TYPE, ['params' => ['maxAgeDays' => 7]], 400, 'maxAgeDays out of range'],
            [ActivityPurgeJob::TYPE, ['params' => 'x'], 400, 'params must be an object'],
        ];
        foreach ($cases as [$key, $body, $status, $message]) {
            $response = $this->call('PATCH', '/jobs/' . $key, $body);

            $this->assertSame($status, $response->get_status(), $message);
            $this->assertSame(['success' => false, 'error' => $message, 'message' => $message], $response->get_data());
        }
        $this->assertFalse(get_option(OptionNames::JOBS));
        $this->assertSame('daily', wp_get_schedule(JobScheduler::PURGE_HOOK));
    }

    public function test_run_now_queues_the_job_and_the_next_cron_spawn_runs_it(): void
    {
        $response = $this->call('POST', '/jobs/' . ActivityPurgeJob::TYPE . '/trigger');

        $jobId = $response->get_data()['jobId'];
        $this->assertMatchesRegularExpression('/^manual_local_activity-purge_\d{13}$/', $jobId);
        // Queued, not run: the request did no purge.
        $queued = $this->queued(ActivityPurgeJob::TYPE);
        $this->assertCount(1, $queued);
        $this->assertSame(JobStatus::PENDING, $queued[0]['status']);
        $this->assertSame(['manual' => true, 'jobId' => $jobId], json_decode($queued[0]['payload'], true));
        $this->assertSame(0, $this->call('GET', '/jobs/logs')->get_data()['total']);
        $this->assertNotFalse(wp_next_scheduled(JobScheduler::RUN_HOOK, [$queued[0]['_id']]));

        // What WP-Cron does with the single event.
        do_action(JobScheduler::RUN_HOOK, $queued[0]['_id']);

        $logs = $this->call('GET', '/jobs/logs')->get_data();
        $this->assertSame(1, $logs['total']);
        $log = $logs['logs'][0];
        $this->assertSame($queued[0]['_id'], $log['_id']);
        $this->assertSame(ActivityPurgeJob::TYPE, $log['jobName']);
        $this->assertSame(JobScheduler::PURGE_HOOK, $log['queueName']);
        $this->assertSame('local', $log['cid']);
        $this->assertSame($jobId, $log['bullJobId']);
        $this->assertSame(JobStatus::SUCCESS, $log['status']);
        $this->assertIsString($log['startedAt']);
        $this->assertIsString($log['completedAt']);
        $this->assertIsInt($log['durationMs']);
        $this->assertGreaterThanOrEqual(0, $log['durationMs']);
        $this->assertArrayNotHasKey('error', $log);
        $this->assertEquals((object) ['attempts' => 1, 'manual' => true], $log['metadata']);

        $last = $this->job(ActivityPurgeJob::TYPE)['lastLog'];
        $this->assertSame(JobStatus::SUCCESS, $last['status']);
        $this->assertSame($log['startedAt'], $last['startedAt']);
        $this->assertNull($last['error']);
    }

    public function test_run_now_of_the_backfill_starts_from_the_first_post(): void
    {
        $this->call('POST', '/jobs/' . PostBackfillJob::TYPE . '/trigger');

        $queued = $this->queued(PostBackfillJob::TYPE);
        $this->assertCount(1, $queued);
        $this->assertSame(0, json_decode($queued[0]['payload'], true)['after']);
    }

    public function test_run_now_of_the_import_of_native_comments_starts_from_the_first_comment(): void
    {
        $this->call('POST', '/jobs/' . NativeImportJob::TYPE . '/trigger');

        $queued = $this->queued(NativeImportJob::TYPE);
        $this->assertCount(1, $queued);
        $this->assertSame(0, json_decode($queued[0]['payload'], true)['after']);
        $this->assertTrue($this->job(NativeImportJob::TYPE)['readOnly']);
        $this->assertSame(
            'Unknown or read-only job: comments-import',
            $this->call('PATCH', '/jobs/' . NativeImportJob::TYPE, ['enabled' => false])->get_data()['message']
        );
    }

    public function test_the_log_shows_failures_and_filters_by_name_and_status(): void
    {
        $this->insertRun('aaaaaaaaaaaaaaaaaaaa0001', ActivityPurgeJob::TYPE, JobStatus::SUCCESS, 1, null, 0);
        $this->insertRun('aaaaaaaaaaaaaaaaaaaa0002', PostBackfillJob::TYPE, JobStatus::FAILED, 5, 'Boom', 60_000);
        $this->insertRun('aaaaaaaaaaaaaaaaaaaa0003', PostBackfillJob::TYPE, JobStatus::PENDING, 1, 'Retry', 120_000);
        $this->insertRun('aaaaaaaaaaaaaaaaaaaa0004', ActivityPurgeJob::TYPE, JobStatus::RUNNING, 1, null, 180_000);
        $this->insertRun('aaaaaaaaaaaaaaaaaaaa0005', ActivityPurgeJob::TYPE, JobStatus::PENDING, 0, null, 240_000);

        $all = $this->call('GET', '/jobs/logs')->get_data();
        $this->assertSame(4, $all['total']);
        $this->assertSame(['0004', '0003', '0002', '0001'], self::suffixes($all['logs']));
        $this->assertSame(
            [JobStatus::RUNNING, JobStatus::FAILED, JobStatus::FAILED, JobStatus::SUCCESS],
            array_column($all['logs'], 'status')
        );
        $this->assertNull($all['logs'][0]['completedAt']);
        $this->assertNull($all['logs'][0]['durationMs']);
        $this->assertSame(['message' => 'Retry', 'stack' => ''], $all['logs'][1]['error']);
        $this->assertSame(30_000, $all['logs'][2]['durationMs']);

        $filters = [
            [['status' => 'failed'], ['0003', '0002']],
            [['status' => 'success'], ['0001']],
            [['status' => 'completed'], ['0001']],
            [['status' => 'running'], ['0004']],
            [['status' => 'active'], ['0004']],
            [['status' => 'pending'], []],
            [['jobName' => ActivityPurgeJob::TYPE], ['0004', '0001']],
            [['jobName' => PostBackfillJob::TYPE, 'status' => 'failed'], ['0003', '0002']],
            [['jobName' => 'nothing'], []],
        ];
        foreach ($filters as [$query, $expected]) {
            $logs = $this->call('GET', '/jobs/logs', null, $query)->get_data();
            $this->assertSame($expected, self::suffixes($logs['logs']), (string) wp_json_encode($query));
            $this->assertSame(count($expected), $logs['total']);
        }

        $page = $this->call('GET', '/jobs/logs', null, ['page' => '2', 'limit' => '3'])->get_data();
        $this->assertSame(['0001'], self::suffixes($page['logs']));
        $this->assertSame([4, 2, 3], [$page['total'], $page['page'], $page['limit']]);
        $capped = $this->call('GET', '/jobs/logs', null, ['limit' => '1000'])->get_data();
        $this->assertSame(100, $capped['limit']);

        $jobs = $this->call('GET', '/jobs')->get_data()['jobs'];
        $this->assertSame(JobStatus::RUNNING, $jobs[0]['lastLog']['status']);
        $this->assertSame(JobStatus::FAILED, $jobs[1]['lastLog']['status']);
        $this->assertSame(['message' => 'Retry', 'stack' => ''], $jobs[1]['lastLog']['error']);
    }

    /**
     * A J1 entry by key.
     *
     * @return array<string, mixed>
     */
    private function job(string $key): array
    {
        foreach ($this->call('GET', '/jobs')->get_data()['jobs'] as $job) {
            if ($key === $job['key']) {
                return $job;
            }
        }
        $this->fail('No job ' . $key);
    }

    /**
     * Stores a job as the runner leaves it: started some milliseconds after a fixed instant, updated 30 s later.
     */
    private function insertRun(
        string $id,
        string $type,
        string $status,
        int $attempts,
        ?string $error,
        int $offsetMs
    ): void {
        global $wpdb;
        $base = 1_796_428_800_000 + $offsetMs;
        $wpdb->insert(
            (new TableRegistry($wpdb->prefix))->name(TableRegistry::JOBS),
            [
                '_id' => $id,
                'type' => $type,
                'payload' => '[]',
                'status' => $status,
                'attempts' => $attempts,
                'max_attempts' => 5,
                'run_after' => SqlDateTime::fromMilliseconds($base),
                'locked_until' => JobStatus::RUNNING === $status
                    ? SqlDateTime::fromMilliseconds($base + 300_000)
                    : null,
                'last_error' => $error,
                'created_at' => SqlDateTime::fromMilliseconds($base),
                'updated_at' => SqlDateTime::fromMilliseconds($base + 30_000),
                'started_at' => 0 === $attempts ? null : SqlDateTime::fromMilliseconds($base),
            ],
            ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s']
        );
    }

    /**
     * The last four characters of each log's `_id`.
     *
     * @param list<array<string, mixed>> $logs
     * @return list<string>
     */
    private static function suffixes(array $logs): array
    {
        return array_map(static fn (array $log): string => substr((string) $log['_id'], -4), $logs);
    }
}
