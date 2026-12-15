<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin;

use Quelora\Comments\Api\Admin\Jobs\JobCatalog;
use Quelora\Comments\Api\Admin\Jobs\JobLogsController;
use Quelora\Comments\Api\Admin\Jobs\JobsController;
use Quelora\Comments\Cloud\Sync\CloudSyncStatus;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use wpdb;

/**
 * The admin controllers of the jobs screen (specs/admin-api.md J1–J4), over the job queue and its WP-Cron events.
 */
final class JobRoutes
{
    /**
     * @param wpdb          $db        WordPress database access.
     * @param TableRegistry $tables    Table names of the current site.
     * @param JobQueue      $queue     The job queue.
     * @param JobSwitches   $switches  Which jobs run on their own.
     * @param JobScheduler  $scheduler The queue's WP-Cron events.
     * @param Clock           $clock     Time source.
     * @param CloudSyncStatus $sync      The cloud sync jobs' status (cloud mode).
     * @param ExtensionPoints|null $extensions The enabled extensions' job types; null for none.
     */
    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private JobQueue $queue,
        private JobSwitches $switches,
        private JobScheduler $scheduler,
        private Clock $clock,
        private CloudSyncStatus $sync,
        private ?ExtensionPoints $extensions = null
    ) {
    }

    /**
     * The controllers.
     *
     * @return list<AdminController>
     */
    public function controllers(): array
    {
        $runs = new JobLogQuery($this->db, $this->tables);
        $catalog = new JobCatalog($this->extensions);

        return [
            new JobsController(
                $this->switches,
                $this->scheduler,
                $this->queue,
                $runs,
                $this->clock,
                $this->sync,
                $catalog
            ),
            new JobLogsController($runs, $catalog),
        ];
    }
}
