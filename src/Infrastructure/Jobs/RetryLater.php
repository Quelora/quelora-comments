<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use RuntimeException;
use Throwable;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * A failure after which the job must not run again before a given delay: a remote service answered "too many
 * requests" and said when to come back (`Retry-After`). The runner waits for the longer of this delay and its own
 * backoff (JobRunner), at most a day.
 */
final class RetryLater extends RuntimeException
{
    /** Longest wait honoured, whatever the service asked. */
    public const MAX_MS = 86_400_000;

    /**
     * @param int       $delayMs  Milliseconds to wait at least.
     * @param Throwable $previous The failure; its message is the job's error.
     */
    public function __construct(public int $delayMs, Throwable $previous)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}
