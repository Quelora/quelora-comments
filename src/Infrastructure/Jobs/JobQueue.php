<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Adds work to the internal queue, for the runner to do outside the visitor's request.
 */
final class JobQueue
{
    /**
     * @param JobRepository     $jobs     Queue storage.
     * @param JobRegistry       $registry Known types and their attempts.
     * @param ObjectIdGenerator $ids      `_id` source.
     * @param Clock             $clock    Time of `run_after` and the stored dates.
     */
    public function __construct(
        private JobRepository $jobs,
        private JobRegistry $registry,
        private ObjectIdGenerator $ids,
        private Clock $clock
    ) {
    }

    /**
     * Enqueues a job; returns its id.
     *
     * @param array<mixed> $payload Handed to the handler; encodable as JSON. No secrets: it is stored in plain text.
     * @param int          $delayMs Earliest start, from now.
     * @throws UnknownJobType When the type is not registered.
     * @throws DatabaseError
     */
    public function enqueue(string $type, array $payload = [], int $delayMs = 0): string
    {
        $maxAttempts = $this->registry->maxAttempts($type);
        $now = $this->clock->milliseconds();
        $id = $this->ids->generate();
        $this->jobs->insert(new JobRecord(
            id: $id,
            type: $type,
            payload: $payload,
            status: JobStatus::PENDING,
            attempts: 0,
            maxAttempts: $maxAttempts,
            runAfter: SqlDateTime::fromMilliseconds($now + max(0, $delayMs)),
            lockedUntil: null,
            lastError: null,
            createdAt: SqlDateTime::fromMilliseconds($now),
            updatedAt: SqlDateTime::fromMilliseconds($now)
        ));

        return $id;
    }

    /**
     * Enqueues a job unless one of the same type waits or runs (recurring maintenance); returns its id, or null when
     * one is already queued.
     *
     * @param array<mixed> $payload
     * @throws UnknownJobType When the type is not registered.
     * @throws DatabaseError
     */
    public function enqueueOnce(string $type, array $payload = []): ?string
    {
        return $this->jobs->hasOpen($type) ? null : $this->enqueue($type, $payload);
    }

    /**
     * Makes the jobs of a type that wait for a retry (or a later start) due now; returns how many.
     *
     * @throws DatabaseError
     */
    public function retryNow(string $type): int
    {
        return $this->jobs->makeDue($type, SqlDateTime::fromMilliseconds($this->clock->milliseconds()));
    }
}
