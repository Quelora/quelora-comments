<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Usage;

/**
 * The thresholds of the advice and of the Site Health checks (specs/usage-capacity.md §5). Requests and calls are
 * per day over the last 7 days; times are averages of the measured requests over the same days.
 */
final class UsageThresholds
{
    /** Plugin REST requests a day from which a persistent object cache is recommended. */
    public const BUSY_REQUESTS_PER_DAY = 5000;

    /** Average route time, in milliseconds, from which a persistent object cache is recommended. */
    public const SLOW_ROUTE_MS = 300;

    /** Seconds the queue's every-minute event may be overdue before a real cron is recommended. */
    public const CRON_LATE_SECONDS = 600;

    /** Seconds overdue from which WP-Cron is considered stopped while it is disabled (critical). */
    public const CRON_STOPPED_SECONDS = 3600;

    /** Jobs due and waiting from which the queue is considered behind. */
    public const QUEUE_BACKLOG = 200;

    /** Calls a day to outside services from which lowering optional work is recommended. */
    public const CALLS_PER_DAY = 1000;

    /** Plugin REST requests a day from which the site may need more infrastructure than its hosting. */
    public const CLOUD_REQUESTS_PER_DAY = 50000;

    /** Average route time, in milliseconds, from which the site may need more infrastructure. */
    public const CLOUD_ROUTE_MS = 500;

    /** Share of the memory limit a request's peak may reach before it is a warning. */
    public const MEMORY_WARNING = 0.75;

    /** Share of the memory limit a request's peak may reach before it is critical. */
    public const MEMORY_CRITICAL = 0.9;
}
