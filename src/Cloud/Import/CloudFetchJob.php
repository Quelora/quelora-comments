<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Job `cloud-import-fetch`: one stretch of the download of the package Quelora Cloud makes for the site (CloudFetch),
 * then the next job, at once while slices remain or later while the cloud makes the package.
 */
final class CloudFetchJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-import-fetch';

    /** Attempts of one job before the download shows as stopped (then Retry goes on from the bytes held). */
    public const MAX_ATTEMPTS = 8;

    /** @var Closure(): CloudFetch */
    private Closure $fetch;

    /**
     * @param Closure(): CloudFetch $fetch The download, built when a job runs.
     * @param JobQueue              $queue Receives the next job.
     */
    public function __construct(Closure $fetch, private JobQueue $queue)
    {
        $this->fetch = $fetch;
    }

    /**
     * The payload of a run's download.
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
     * @throws RetryLater When the cloud did not answer.
     * @throws ExportFailure
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $run = $payload['run'] ?? null;
        if (!is_string($run)) {
            return;
        }
        $delay = ($this->fetch)()->advance($run, $deadline);
        if (null !== $delay) {
            $this->queue->enqueue(self::TYPE, self::payload($run), $delay);
        }
    }
}
