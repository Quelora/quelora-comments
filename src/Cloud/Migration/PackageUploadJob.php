<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Job `cloud-upload`: one stretch of the upload of the migration's package to Quelora Cloud (PackageUploader), then
 * the next job, at once while slices remain or later while the cloud imports. A cloud that does not answer makes the
 * job wait and try again (RetryLater); the slices already sent stay sent.
 */
final class PackageUploadJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-upload';

    /** Attempts of one job before the upload shows as stopped (then Retry starts a new one where the cloud is). */
    public const MAX_ATTEMPTS = 8;

    /** @var Closure(): PackageUploader */
    private Closure $uploader;

    /**
     * @param Closure(): PackageUploader $uploader The uploader, built when a job runs.
     * @param JobQueue                   $queue    Receives the next job.
     */
    public function __construct(Closure $uploader, private JobQueue $queue)
    {
        $this->uploader = $uploader;
    }

    /**
     * The payload of the upload of a migration.
     *
     * @return array{migration: string}
     */
    public static function payload(string $migrationId): array
    {
        return ['migration' => $migrationId];
    }

    /**
     * {@inheritDoc}
     *
     * @throws RetryLater When the cloud did not answer.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $migration = $payload['migration'] ?? null;
        if (!is_string($migration)) {
            return;
        }
        $delay = ($this->uploader)()->advance($migration, $deadline);
        if (null !== $delay) {
            $this->queue->enqueue(self::TYPE, self::payload($migration), $delay);
        }
    }
}
