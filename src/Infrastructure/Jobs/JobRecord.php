<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_jobs`.
 *
 * @immutable
 */
final class JobRecord
{
    /**
     * @param string               $id          `_id`.
     * @param string               $type        Registered job type.
     * @param array<mixed>         $payload     What the handler receives.
     * @param string               $status      One of JobStatus::ALL.
     * @param int                  $attempts    Runs started so far, the current one included.
     * @param int                  $maxAttempts Runs allowed before the job fails.
     * @param string               $runAfter    `datetime(3)`: not run before this instant.
     * @param string|null          $lockedUntil `datetime(3)`: the claim of the runner holding the job, which also
     *                                          identifies that claim.
     * @param string|null          $lastError   Message of the last failure.
     * @param string               $createdAt   `datetime(3)`.
     * @param string               $updatedAt   `datetime(3)`.
     * @param string|null          $startedAt   `datetime(3)`: when the last attempt was claimed; null before the
     *                                          first one (and for jobs claimed before migration 4).
     */
    public function __construct(
        public string $id,
        public string $type,
        public array $payload,
        public string $status,
        public int $attempts,
        public int $maxAttempts,
        public string $runAfter,
        public ?string $lockedUntil,
        public ?string $lastError,
        public string $createdAt,
        public string $updatedAt,
        public ?string $startedAt = null
    ) {
        Guard::objectId($id);
        Guard::oneOf('status', $status, JobStatus::ALL);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Row::string($row, '_id'),
            type: Row::string($row, 'type'),
            payload: Row::json($row, 'payload') ?? [],
            status: Row::string($row, 'status'),
            attempts: Row::int($row, 'attempts'),
            maxAttempts: Row::int($row, 'max_attempts'),
            runAfter: Row::string($row, 'run_after'),
            lockedUntil: Row::nullableString($row, 'locked_until'),
            lastError: Row::nullableString($row, 'last_error'),
            createdAt: Row::string($row, 'created_at'),
            updatedAt: Row::string($row, 'updated_at'),
            startedAt: Row::nullableString($row, 'started_at')
        );
    }
}
