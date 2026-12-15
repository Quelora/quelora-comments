<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;

/**
 * A job type an extension adds to the plugin's queue while it is on (ExtensionHooks::job()), listed on the jobs
 * screen like the plugin's own (specs/gamification.md §11.1 item 4).
 *
 * A recurring job is queued by a WP-Cron event of its own at its recurrence (JobScheduler), as the activity purge
 * is, and the jobs screen can switch it off; a job without a recurrence is queued by the extension (JobQueue) and is
 * read-only there. A recurring job with a due check is queued only when the check says there is work: an idle site
 * then writes no job row at every recurrence (the check's own read is all it costs).
 *
 * @immutable
 */
final class ExtensionJob
{
    /** Every minute (the queue runner's own recurrence). */
    public const EVERY_MINUTE = JobScheduler::EVERY_MINUTE;

    /** WordPress's hourly recurrence. */
    public const HOURLY = 'hourly';

    /** WordPress's daily recurrence. */
    public const DAILY = 'daily';

    /**
     * @param string      $type        The queue's job type (JobRegistry rules), also its key on the jobs screen.
     * @param JobHandler  $handler     Does the work.
     * @param int         $maxAttempts Attempts before the queue gives up.
     * @param string|null $recurrence  EVERY_MINUTE, HOURLY or DAILY; null for a job queued on demand.
     * @param (Closure(): bool)|null $due Whether a recurring run has work; null to queue it at every recurrence.
     * @throws InvalidArgumentException When the recurrence is unknown.
     */
    public function __construct(
        public string $type,
        public JobHandler $handler,
        public int $maxAttempts = JobRegistry::DEFAULT_MAX_ATTEMPTS,
        public ?string $recurrence = null,
        public ?Closure $due = null
    ) {
        if (null !== $recurrence && !in_array($recurrence, [self::EVERY_MINUTE, self::HOURLY, self::DAILY], true)) {
            throw new InvalidArgumentException('A job recurs every minute, hourly or daily.');
        }
    }

    /**
     * The WP-Cron hook that queues a recurring job.
     */
    public function hook(): string
    {
        return JobScheduler::RECURRING_HOOK_PREFIX . $this->type;
    }
}
