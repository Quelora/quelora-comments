<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

/**
 * Values of `quelora_jobs.status` (specs/schema.sql): the job log vocabulary of the admin API, plus `pending`.
 */
final class JobStatus
{
    /** Waiting for `run_after`, or for a retry. */
    public const PENDING = 'pending';

    /** Claimed by a runner until `locked_until`. */
    public const RUNNING = 'running';

    /** Finished without error. */
    public const SUCCESS = 'success';

    /** Gave up after `max_attempts`, or has no handler. */
    public const FAILED = 'failed';

    /** @var list<string> */
    public const ALL = [self::PENDING, self::RUNNING, self::SUCCESS, self::FAILED];
}
