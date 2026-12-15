<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use RuntimeException;
use Throwable;

/**
 * Raised when a migration throws; carries the version that could not be applied.
 */
final class MigrationFailed extends RuntimeException
{
    /**
     * @param int       $version  Version of the migration that failed.
     * @param Throwable $previous The original error.
     */
    public function __construct(private int $version, Throwable $previous)
    {
        parent::__construct(
            sprintf('Migration %d failed: %s', $version, $previous->getMessage()),
            0,
            $previous
        );
    }

    /**
     * Version of the migration that failed.
     */
    public function version(): int
    {
        return $this->version;
    }
}
