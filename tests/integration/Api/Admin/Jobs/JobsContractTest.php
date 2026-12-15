<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Jobs;

use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Tests\Contract\Harness\ContractAssert;
use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * J1–J4 (specs/admin-api.md §3.6) against the golden fixtures.
 *
 * Documented differences, applied to the expected bodies:
 * - The catalogue is the plugin's (Q9, JobCatalog): `activity-purge`, and the read-only `posts-backfill`,
 *   `comments-import`, `cloud-export` and `cloud-import` (D50: import and export batches join the list), not the
 *   original's four jobs. The cases that name an original job send `activity-purge` instead; J1's entries keep the
 *   recorded fields.
 *   `systemJobs` is empty: the recording's session was the original's `god` account, which also sees the system
 *   jobs; §3.6 lists none.
 * - Errors also carry `success: false` and `message` (§0.6).
 * - J3 answers the clean `job` shape for `{enabled}` too (D15), and no `params`: no job has a `configSchema`, so the
 *   params case sends none.
 */
final class JobsContractTest extends JobsTestCase
{
    public function test_the_list_keeps_the_recorded_fields(): void
    {
        $fixture = $this->fixture('jobs/list');
        $recorded = array_keys(get_object_vars($fixture->responseBody->jobs[0]));
        sort($recorded);

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $fixture->responseBody->jobs = [
            self::job(ActivityPurgeJob::TYPE, 'quelora_comments_purge_activities', 'daily', false),
            self::job('posts-backfill', 'quelora_comments_run_jobs', '', true),
            self::job('comments-import', 'quelora_comments_run_jobs', '', true),
            self::job('cloud-export', 'quelora_comments_run_jobs', '', true),
            self::job('cloud-import', 'quelora_comments_run_jobs', '', true),
        ];
        $fixture->responseBody->systemJobs = [];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        foreach ($fixture->responseBody->jobs as $job) {
            $fields = array_keys(get_object_vars($job));
            sort($fields);
            $this->assertSame($recorded, $fields);
        }
    }

    public function test_the_logs_answer_as_recorded(): void
    {
        foreach (['jobs/logs', 'jobs/logs-filtered'] as $case) {
            $fixture = $this->fixture($case);

            $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

            ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        }
    }

    public function test_the_logs_filters_take_any_text(): void
    {
        // A job name with accents, typographic quotes, punctuation or emoji used to answer 500: wpdb refused it in
        // the query. No job has such a name or status.
        foreach (['ñandú', 'Lucía Fernández', 'it’s', '¿qué?', '🙂'] as $query) {
            foreach (['jobName', 'status'] as $filter) {
                $fixture = $this->fixture('jobs/logs-filtered');
                $fixture->query->{$filter} = $query;

                $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

                $this->assertSame(200, $response->status, $filter . ' ' . $query);
                $this->assertSame(0, $response->body->total, $filter . ' ' . $query);
            }
        }
    }

    public function test_an_update_answers_the_clean_shape(): void
    {
        $fixture = $this->fixture('jobs/update');
        $fixture->path = '/jobs/' . ActivityPurgeJob::TYPE;

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $fixture->responseBody = (object) [
            'success' => true,
            'job' => (object) ['key' => ActivityPurgeJob::TYPE, 'enabled' => true],
        ];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_an_update_with_params_answers_as_recorded_without_params(): void
    {
        $fixture = $this->fixture('jobs/update-params');
        $fixture->path = '/jobs/' . ActivityPurgeJob::TYPE;
        $fixture->body->params = (object) [];

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $fixture->responseBody->job = (object) ['key' => ActivityPurgeJob::TYPE, 'enabled' => true];
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    public function test_unknown_jobs_answer_as_recorded(): void
    {
        foreach (['jobs/update-unknown', 'jobs/trigger-unknown'] as $case) {
            $fixture = $this->fixture($case);

            $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

            self::withMessage($fixture);
            ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
        }
    }

    public function test_a_trigger_answers_as_recorded(): void
    {
        $fixture = $this->fixture('jobs/trigger');
        $fixture->path = '/jobs/' . ActivityPurgeJob::TYPE . '/trigger';

        $response = $this->dispatcher()->dispatch($fixture, ['CID' => self::CID]);

        $jobId = $response->body->jobId ?? null;
        $this->assertIsString($jobId);
        $this->assertMatchesRegularExpression('/^manual_local_activity-purge_\d{13}$/', $jobId);
        $fixture->responseBody->jobId = 'manual_<cid>_activity-purge_<epoch-ms>';
        ContractAssert::matches($fixture, $response, ['CID' => self::CID]);
    }

    /**
     * A J1 entry of the catalogue.
     */
    private static function job(string $key, string $queue, string $schedule, bool $readOnly): object
    {
        return (object) [
            'key' => $key,
            'type' => 'client',
            'queueName' => $queue,
            'enabled' => true,
            'cronExpression' => $schedule,
            'defaultCron' => $schedule,
            'enterprise' => false,
            'readOnly' => $readOnly,
            'configSchema' => null,
            'params' => null,
            'lastLog' => null,
        ];
    }

    /**
     * Adds §0.6's `success: false` and `message` to a recorded `{"error": ...}`.
     */
    private static function withMessage(Fixture $fixture): void
    {
        $error = $fixture->responseBody->error;
        $fixture->responseBody = (object) ['success' => false, 'error' => $error, 'message' => $error];
    }
}
