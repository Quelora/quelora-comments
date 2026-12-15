<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

/**
 * The work behind one job type. A handler signals failure by throwing; the runner then retries the job with backoff
 * until its attempts run out. Handlers must be safe to run again after a failure part-way through.
 */
interface JobHandler
{
    /**
     * Does the job.
     *
     * @param array<mixed> $payload  What was enqueued with the job.
     * @param Deadline     $deadline End of the runner's budget; long work stops when it has passed.
     */
    public function handle(array $payload, Deadline $deadline): void;
}
