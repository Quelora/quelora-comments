<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use JsonException;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * `cloud-export` (stage 5.6): one step of the export named in the payload (`{"run": <id>}`): one batch of 1,000
 * documents, client.json, the manifest, one file into the ZIP or the cleanup; then it queues the next step. The runner
 * claims the next one in the same run while its budget lasts, so an export goes as fast as the queue allows without
 * any job running long. A failed step is retried with the queue's backoff from the same state; after its attempts
 * the export shows as failed, and the Cloud tab's retry queues it again from there.
 */
final class ExportJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-export';

    /** @var Closure(): CloudExport */
    private Closure $export;

    /**
     * @param Closure(): CloudExport $export The export, built when a job runs.
     */
    public function __construct(Closure $export)
    {
        $this->export = $export;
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
            ($this->export)()->continue($run);
        }
    }
}
