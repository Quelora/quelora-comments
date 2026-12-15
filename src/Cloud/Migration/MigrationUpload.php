<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * The jobs of the upload of the migration's package to Quelora Cloud, as the migration sees them: it starts the
 * upload's first job and asks whether one is still open (a running upload without one stopped after its attempts).
 */
interface MigrationUpload
{
    /**
     * Queues the upload's first job for the migration and asks the queue to run soon.
     *
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function queue(string $migrationId): void;

    /**
     * Whether a job of the upload waits or runs.
     *
     * @throws DatabaseError
     */
    public function running(): bool;

    /**
     * The error of the upload's last job that did not succeed, or null.
     *
     * @throws DatabaseError
     */
    public function lastError(): ?string;
}
