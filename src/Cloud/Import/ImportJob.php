<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use JsonException;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * `cloud-import` (stage 5.8): one step of the import named in the payload (`{"run": <id>}`), ImportSteps: one file
 * extracted and checked, the settings, one batch of 1,000 documents, one batch of links, one counter batch, the
 * switch or the cleanup; then it queues the next step. The runner claims the next one in the same run while its
 * budget lasts. A failed step is retried with the queue's backoff from the same state (every write is keyed by
 * `_id`); after its attempts the import shows as failed, and a retry queues it again from there. It runs in every
 * mode: the way back from cloud mode is an import.
 */
final class ImportJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-import';

    /** @var Closure(): CloudImport */
    private Closure $import;

    /**
     * @param Closure(): CloudImport $import The import, built when a job runs.
     */
    public function __construct(Closure $import)
    {
        $this->import = $import;
    }

    /**
     * The payload of a step of a run.
     *
     * @return array{run: string}
     */
    public static function payload(string $runId): array
    {
        return ['run' => $runId];
    }

    /**
     * {@inheritDoc}
     *
     * @throws ExportFailure
     * @throws DatabaseError
     * @throws JsonException
     * @throws UnknownJobType
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $run = $payload['run'] ?? null;
        if (is_string($run)) {
            ($this->import)()->continue($run);
        }
    }
}
