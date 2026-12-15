<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Jobs;

use Quelora\Comments\Cloud\Sync\CloudBackfillJob;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The jobs screen (specs/admin-api.md §3.6 J1, J3, J4; `manage_options`, decision D47), over the queue of stage 1
 * and its WP-Cron events (decision D50).
 *
 * - J1 lists JobCatalog with each job's switch and last run. The schedule is a WP-Cron recurrence name, shown only.
 * - J3 switches a job on or off and reconciles its WP-Cron event (JobScheduler::schedule()). The cron schedule is
 *   never changed (403 as the original's non-god answer) and no job takes parameters (400 for any).
 * - J4 queues one run of the job, marked manual, and asks WP-Cron to run the queue at its next spawn
 *   (JobScheduler::runSoon()); the request does no other work. The run then shows in J2. For the cloud jobs queued
 *   by WordPress events it makes their waiting runs due now instead (JobCatalog::retriesOnTrigger()).
 * - In cloud mode J1 also lists the cloud sync jobs and adds `cloudSync`, their status (CloudSyncStatus,
 *   specs/cloud-mode.md §6.4); in local mode the answer is the recorded shape.
 *
 * Errors carry both `error` and `message` (§0.6).
 */
final class JobsController extends AdminController
{
    /** J3's answer to a cron schedule. */
    public const CRON_REFUSED = 'Only god role can modify the cron schedule';

    private JobCatalog $catalog;

    /**
     * @param JobSwitches  $switches  Which jobs run on their own.
     * @param JobScheduler $scheduler The WP-Cron events.
     * @param JobQueue     $queue     Receives the runs started by hand.
     * @param JobLogQuery  $runs      The last runs.
     * @param Clock           $clock     The time of J4's job id.
     * @param CloudSyncStatus $sync      The mode and the cloud sync jobs' status.
     * @param JobCatalog|null $catalog   The jobs of the screen; null for the plugin's own.
     */
    public function __construct(
        private JobSwitches $switches,
        private JobScheduler $scheduler,
        private JobQueue $queue,
        private JobLogQuery $runs,
        private Clock $clock,
        private CloudSyncStatus $sync,
        ?JobCatalog $catalog = null
    ) {
        $this->catalog = $catalog ?? new JobCatalog();
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/jobs',
                AdminCapability::JOBS,
                fn (): WP_REST_Response => $this->list(),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'PATCH',
                '/jobs/(?P<jobKey>[^/]+)',
                AdminCapability::JOBS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->update($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'POST',
                '/jobs/(?P<jobKey>[^/]+)/trigger',
                AdminCapability::JOBS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->trigger($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * J1.
     *
     * @throws DatabaseError
     */
    private function list(): WP_REST_Response
    {
        $cloud = $this->sync->cloudMode();
        $jobs = [];
        foreach ($this->catalog->jobs($cloud) as $job) {
            $last = $this->runs->latest($job->key);
            $jobs[] = [
                'key' => $job->key,
                'type' => 'client',
                'queueName' => $job->queueName,
                'enabled' => $job->readOnly || $this->switches->isEnabled($job->key),
                'cronExpression' => $job->schedule,
                'defaultCron' => $job->schedule,
                'enterprise' => false,
                'readOnly' => $job->readOnly,
                'configSchema' => null,
                'params' => null,
                'lastLog' => null === $last ? null : JobRun::summary($last),
            ];
        }

        $answer = ['jobs' => $jobs, 'systemJobs' => []];
        if ($cloud) {
            $answer['cloudSync'] = $this->sync->describe();
        }

        return $this->json($answer);
    }

    /**
     * J3.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function update(WP_REST_Request $request): WP_REST_Response
    {
        $key = Input::path($request, 'jobKey');
        $job = $this->catalog->find($key);
        if (null === $job || $job->readOnly) {
            return AdminResponse::message(400, 'Unknown or read-only job: ' . $key);
        }
        $body = Input::body($request);
        if (array_key_exists('cronExpression', $body)) {
            return AdminResponse::message(403, self::CRON_REFUSED);
        }
        $enabled = $body['enabled'] ?? null;
        if (null !== $enabled && !is_bool($enabled)) {
            return AdminResponse::message(400, 'enabled must be true or false');
        }
        $params = $body['params'] ?? null;
        if (is_array($params) && [] !== $params) {
            // No job has a configSchema, so every parameter is outside it.
            return AdminResponse::message(400, array_key_first($params) . ' out of range');
        }
        if (null !== $params && !is_array($params)) {
            return AdminResponse::message(400, 'params must be an object');
        }

        if (null !== $enabled) {
            $this->switches->setEnabled($key, $enabled);
            $this->scheduler->schedule();
        }

        return $this->json([
            'success' => true,
            'job' => ['key' => $key, 'enabled' => $this->switches->isEnabled($key)],
        ]);
    }

    /**
     * J4.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function trigger(WP_REST_Request $request): WP_REST_Response
    {
        $key = Input::path($request, 'jobKey');
        if (null === $this->catalog->find($key, $this->sync->cloudMode())) {
            return AdminResponse::message(400, 'Unknown job: ' . $key);
        }
        $jobId = sprintf('manual_%s_%s_%d', AdminCid::LOCAL, $key, $this->clock->milliseconds());
        if (JobCatalog::retriesOnTrigger($key)) {
            $this->queue->retryNow($key);
            $this->scheduler->runSoon($jobId);

            return $this->json(['success' => true, 'jobId' => $jobId]);
        }
        $payload = match ($key) {
            PostBackfillJob::TYPE => PostBackfillJob::payload(),
            NativeImportJob::TYPE => NativeImportJob::payload(),
            CloudBackfillJob::TYPE => CloudBackfillJob::payload(),
            default => [],
        } + ['manual' => true, 'jobId' => $jobId];
        $this->scheduler->runSoon($this->queue->enqueue($key, $payload));

        return $this->json(['success' => true, 'jobId' => $jobId]);
    }
}
