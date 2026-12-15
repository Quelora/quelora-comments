<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Jobs;

/**
 * A job of the jobs screen (specs/admin-api.md §3.6): a job type of the queue, the WP-Cron hook that runs or queues
 * it, and its recurrence.
 *
 * @immutable
 */
final class CatalogJob
{
    /**
     * @param string $key       The screen's key, also the queue's job type.
     * @param string $queueName The WP-Cron hook that queues it (its recurrence's), or the queue runner's.
     * @param string $schedule  The WP-Cron recurrence name (decision D50), or empty for a job queued on demand.
     * @param bool   $readOnly  Whether it cannot be switched off: it is queued by the plugin's own events.
     */
    public function __construct(
        public string $key,
        public string $queueName,
        public string $schedule,
        public bool $readOnly
    ) {
    }
}
