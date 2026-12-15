<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;

/**
 * The sync status the Cloud tab (`GET /cloud/status` `sync`) and the jobs screen (J1 `cloudSync`, cloud mode) show
 * (specs/cloud-mode.md §6.4):
 *
 * `{"paused": null | {"at", "code", "cloudCode"}, "pending": n, "retrying": n, "running": n, "failed": n,
 *   "jobs": {"<type>": {"pending", "retrying", "running", "failed"}, …}}`
 *
 * `pending` waits for a first run, `retrying` waits for a retry after a failure (the job log shows the error),
 * `failed` gave up (kept seven days, as every finished job). Read from the queue; calls nothing.
 */
final class CloudSyncStatus
{
    /**
     * @param CloudMode      $mode  The site's mode.
     * @param JobRepository  $jobs  The queue.
     * @param CloudSyncPause $pause The pause of the cloud jobs.
     */
    public function __construct(private CloudMode $mode, private JobRepository $jobs, private CloudSyncPause $pause)
    {
    }

    /**
     * Whether the site is in cloud mode (the jobs screen lists the sync jobs then).
     */
    public function cloudMode(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    /**
     * Lifts the pause (a new key, or a key the cloud accepts again).
     */
    public function resume(): void
    {
        $this->pause->clear();
    }

    /**
     * The status.
     *
     * @return array{paused: array{at: int, code: string, cloudCode: string|null}|null, pending: int, retrying: int,
     *               running: int, failed: int,
     *               jobs: array<string, array{pending: int, retrying: int, running: int, failed: int}>}
     * @throws DatabaseError
     */
    public function describe(): array
    {
        $jobs = $this->jobs->stateOf(CloudSyncJobs::TYPES);
        $totals = ['pending' => 0, 'retrying' => 0, 'running' => 0, 'failed' => 0];
        foreach ($jobs as $state) {
            foreach ($state as $key => $count) {
                $totals[$key] += $count;
            }
        }

        return ['paused' => $this->pause->current()] + $totals + ['jobs' => $jobs];
    }
}
