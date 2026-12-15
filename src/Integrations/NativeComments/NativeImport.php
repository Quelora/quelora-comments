<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Closure;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * The import of native WordPress comments as its triggers see it (stage 4.8): the status screen's button and the
 * `wp quelora-comments import` command start it in the background, the command can also run it in its own process,
 * and both show its progress.
 *
 * Only in local mode: in cloud mode the comments live in Quelora Cloud and the local tables are frozen, so starting or
 * running the import is refused (NativeImportUnavailable; specs/cloud-mode.md §3.6, decision D113), and a batch queued
 * before the switch waits (the registry pauses its job in cloud mode).
 */
final class NativeImport
{
    /** @var Closure(): bool */
    private Closure $available;

    /**
     * @param NativeCommentImporter $importer  The importer.
     * @param NativeComments        $source    The native comments, for the progress.
     * @param EnabledPostTypes      $types     The post types that take comments.
     * @param JobQueue              $queue     Receives the import job.
     * @param JobScheduler          $scheduler Runs the queue soon after a start.
     * @param JobRepository         $jobs      The queue, for the job's state.
     * @param JobLogQuery           $runs      The job's last run, for its error.
     * @param (Closure(): bool)|null $available Whether the site is in local mode, where the import runs; always by
     *                                          default.
     */
    public function __construct(
        private NativeCommentImporter $importer,
        private NativeComments $source,
        private EnabledPostTypes $types,
        private JobQueue $queue,
        private JobScheduler $scheduler,
        private JobRepository $jobs,
        private JobLogQuery $runs,
        ?Closure $available = null
    ) {
        $this->available = $available ?? static fn (): bool => true;
    }

    /**
     * Whether the import can run: the site is in local mode.
     */
    public function available(): bool
    {
        return ($this->available)();
    }

    /**
     * Queues the import from the beginning and asks WP-Cron to run it soon; returns the job's id, or null when an
     * import is already queued or running (it goes on).
     *
     * @throws DatabaseError
     * @throws UnknownJobType          When the job type is not registered.
     * @throws NativeImportUnavailable Outside local mode.
     */
    public function start(): ?string
    {
        if (!$this->available()) {
            throw new NativeImportUnavailable();
        }
        $jobId = $this->queue->enqueueOnce(NativeImportJob::TYPE, NativeImportJob::payload());
        if (null !== $jobId) {
            $this->scheduler->runSoon($jobId);
        }

        return $jobId;
    }

    /**
     * Runs the whole import in this process, batch after batch (the command line, where no time budget applies);
     * returns the totals. `$afterBatch` receives each batch.
     *
     * @param Closure(ImportBatch): void $afterBatch
     * @throws DatabaseError
     * @throws DuplicateRow
     * @throws NativeImportUnavailable Outside local mode.
     */
    public function runAll(Closure $afterBatch, int $batchSize = NativeCommentImporter::BATCH): ImportBatch
    {
        if (!$this->available()) {
            throw new NativeImportUnavailable();
        }
        $after = 0;
        $imported = 0;
        $skipped = 0;
        do {
            $batch = $this->importer->batch($after, $batchSize);
            $after = $batch->lastId;
            $imported += $batch->imported;
            $skipped += $batch->skipped;
            $afterBatch($batch);
        } while ($batch->more);

        return new ImportBatch($after, $imported, $skipped, false);
    }

    /**
     * The import's progress and the state of its jobs.
     *
     * @throws DatabaseError
     */
    public function status(): ImportStatus
    {
        $progress = $this->source->progress($this->types->all());
        $counts = $this->jobs->countByStatus(NativeImportJob::TYPE);
        $last = $this->runs->latest(NativeImportJob::TYPE);
        $error = null !== $last && JobStatus::SUCCESS !== $last->status && '' !== (string) $last->lastError
            ? $last->lastError
            : null;
        $available = $this->available();
        if ($counts[JobStatus::RUNNING] > 0) {
            return new ImportStatus($progress, ImportStatus::RUNNING, null, $available);
        }
        if ($counts[JobStatus::PENDING] > 0) {
            return new ImportStatus($progress, ImportStatus::WAITING, $error, $available);
        }
        if (null !== $last && JobStatus::FAILED === $last->status) {
            return new ImportStatus($progress, ImportStatus::FAILED, $error, $available);
        }

        return new ImportStatus($progress, ImportStatus::IDLE, null, $available);
    }
}
