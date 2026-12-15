<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

/**
 * The import's state for the status screen and the command line: its progress, and what its jobs are doing.
 *
 * @immutable
 */
final class ImportStatus
{
    /** A batch is running. */
    public const RUNNING = 'running';

    /** A batch waits for the queue runner (a new import, a continuation or a retry after a failure). */
    public const WAITING = 'waiting';

    /** The last batch failed and has no attempt left. */
    public const FAILED = 'failed';

    /** No batch is queued. */
    public const IDLE = 'idle';

    /**
     * @param ImportProgress $progress  The comments imported so far.
     * @param string         $state     One of the constants.
     * @param string|null    $lastError The error of the last batch, when it failed (retried or not).
     * @param bool           $available Whether the import can run: only in local mode (NativeImport::available()).
     */
    public function __construct(
        public ImportProgress $progress,
        public string $state,
        public ?string $lastError,
        public bool $available = true
    ) {
    }
}
