<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use JsonException;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * The export of the site's community data to a migration package (stage 5.6, specs/migration-format.md "Export"), as
 * the Cloud tab and its routes see it: start, progress, cancel, retry, the finished package and its expiry.
 *
 * The work runs on the internal queue, one `cloud-export` job per step (ExportJob, ExportSteps), each queuing the
 * next; the run's state is the option ExportRunStore keeps. One export at a time; the finished package is kept for
 * seven days (it holds the provider keys in plain text), until a new export starts or the administrator deletes it.
 *
 * Only in local or migrating mode: in cloud mode the community data lives in the cloud and the local tables are a
 * frozen copy (specs/cloud-mode.md §6.3).
 */
final class CloudExport
{
    /** How long a finished package is kept. */
    public const KEEP_MS = 7 * 86_400_000;

    /** @var Closure(): list<ExportSource|ExportFiles> */
    private Closure $sources;

    /** @var Closure(): list<string> */
    private Closure $warnings;

    /** @var Closure(): string */
    private Closure $siteHost;

    /** @var Closure(ExportRun): void */
    private Closure $finished;

    /**
     * @param ExportRunStore                $store     The current export.
     * @param ExportSteps                   $steps     The steps.
     * @param ExportStorage                 $storage   The files.
     * @param Closure(): list<ExportSource|ExportFiles> $sources The package's collections and folders, core and
     *                                                           extensions.
     * @param Closure(): list<string>       $warnings  The manifest's warnings known at the start (the data of an
     *                                                 enabled extension that is not in the package).
     * @param CloudMode                     $mode      The site's mode.
     * @param JobQueue                      $queue     Receives the jobs.
     * @param JobScheduler                  $scheduler Runs the queue soon after a start or a retry.
     * @param JobRepository                 $jobs      The jobs' state.
     * @param JobLogQuery                   $runs      The last job's error.
     * @param ObjectIdGenerator             $ids       The run's id.
     * @param Clock                         $clock     Times.
     * @param Closure(): string             $siteHost  The site's host name, in the package's file name.
     * @param (Closure(ExportRun): void)|null $finished Called once a package is ready (schedules its expiry).
     */
    public function __construct(
        private ExportRunStore $store,
        private ExportSteps $steps,
        private ExportStorage $storage,
        Closure $sources,
        Closure $warnings,
        private CloudMode $mode,
        private JobQueue $queue,
        private JobScheduler $scheduler,
        private JobRepository $jobs,
        private JobLogQuery $runs,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $siteHost,
        ?Closure $finished = null
    ) {
        $this->sources = $sources;
        $this->warnings = $warnings;
        $this->siteHost = $siteHost;
        $this->finished = $finished ?? static function (ExportRun $run): void {
        };
    }

    /**
     * Starts a new export, discarding the previous package or an export that stopped; returns the run.
     *
     * @param bool $migration Whether the migration to Quelora Cloud starts it (CloudMigration::export()): while the
     *                        site is moving (mode `migrating`) only the migration may, since it records what the
     *                        export starts from.
     * @throws ExportRefused  In cloud mode, while another export runs, or while migrating unless $migration.
     * @throws ExportFailure  When the storage folder cannot be created.
     * @throws DatabaseError
     * @throws UnknownJobType When the job type is not registered.
     */
    public function start(bool $migration = false): ExportRun
    {
        $mode = $this->mode->current();
        if (CloudMode::CLOUD === $mode) {
            $refused = ExportRefused::because(ExportRefused::NOT_LOCAL);
            throw $refused;
        }
        if (CloudMode::MIGRATING === $mode && !$migration) {
            $refused = ExportRefused::because(ExportRefused::MIGRATING);
            throw $refused;
        }
        $previous = $this->store->load();
        // A cancelled export's last job may still be queued: it finds no run of its own and does nothing.
        if (null !== $previous && ExportRun::RUNNING === $previous->status && $this->openJobs() > 0) {
            $refused = ExportRefused::because(ExportRefused::RUNNING);
            throw $refused;
        }
        if (null !== $previous) {
            $this->storage->remove($previous->directory);
            $this->store->clear();
        }

        $now = $this->clock->milliseconds();
        $collections = [];
        foreach (($this->sources)() as $source) {
            $collections[] = new ExportCollection(
                $source->collection(),
                $source->count(),
                0,
                '',
                0,
                null,
                $source instanceof ExportFiles ? $source->directory() : null
            );
        }
        $run = new ExportRun(
            $this->ids->generate(),
            ExportRun::RUNNING,
            ExportRun::STEP_COLLECTIONS,
            $now,
            null,
            $this->storage->newDirectory(),
            self::fileName(($this->siteHost)(), $now),
            $collections,
            0,
            null,
            ($this->warnings)()
        );
        $this->store->save($run);
        $this->scheduler->runSoon($this->queue->enqueue(ExportJob::TYPE, ExportJob::payload($run->id)));

        return $run;
    }

    /**
     * Runs the next step of an export (the job's work) and queues the step after it; nothing when the export was
     * cancelled or replaced meanwhile.
     *
     * @throws ExportFailure  When the step cannot be done; the queue retries the job.
     * @throws DatabaseError
     * @throws JsonException
     * @throws UnknownJobType
     */
    public function continue(string $runId): void
    {
        $run = $this->store->load();
        if (null === $run || $run->id !== $runId || ExportRun::RUNNING !== $run->status) {
            return;
        }
        $this->steps->step($run);

        $current = $this->store->load();
        if (null === $current || $current->id !== $runId || ExportRun::RUNNING !== $current->status) {
            // Cancelled while the step ran: its files go too.
            $this->storage->remove($run->directory);
            return;
        }
        $this->store->save($run);
        if (ExportRun::RUNNING === $run->status) {
            $this->queue->enqueue(ExportJob::TYPE, ExportJob::payload($run->id));
            return;
        }
        ($this->finished)($run);
    }

    /**
     * Queues the stopped export again from where it stopped; false when no export is stopped.
     *
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function retry(): bool
    {
        $run = $this->store->load();
        if (null === $run || ExportRun::RUNNING !== $run->status || $this->openJobs() > 0) {
            return false;
        }
        $this->scheduler->runSoon($this->queue->enqueue(ExportJob::TYPE, ExportJob::payload($run->id)));

        return true;
    }

    /**
     * Cancels the running export or deletes the finished package, with every file; false when there is none.
     */
    public function cancel(): bool
    {
        $run = $this->store->load();
        if (null === $run) {
            return false;
        }
        $this->store->clear();
        $this->storage->remove($run->directory);

        return true;
    }

    /**
     * Deletes a finished package older than KEEP_MS (and nothing else); the expiry event and the status call it.
     */
    public function expire(): void
    {
        $run = $this->store->load();
        if (
            null !== $run && ExportRun::DONE === $run->status && null !== $run->finishedAt
            && $this->clock->milliseconds() - $run->finishedAt >= self::KEEP_MS
        ) {
            $this->cancel();
        }
    }

    /**
     * The finished package's path, name and size, for the download; null when none is ready.
     *
     * @return array{path: string, file: string, size: int}|null
     */
    public function package(): ?array
    {
        $this->expire();
        $run = $this->store->load();
        if (null === $run || ExportRun::DONE !== $run->status) {
            return null;
        }
        $size = $this->storage->size($run->directory, $run->file);

        return null === $size
            ? null
            : ['path' => $this->storage->path($run->directory, $run->file), 'file' => $run->file, 'size' => $size];
    }

    /**
     * The export as the Cloud tab shows it.
     *
     * `status`: `idle` (none), `running` (a job waits or runs; `error` set while a failed step waits for its retry),
     * `failed` (stopped after its retries: retry or start again), `done` (the package can be downloaded until
     * `package.expiresAt`). `progress`: steps done of the total (each batch of 1,000 documents, client.json, the
     * manifest, each file of the ZIP, the cleanup). No path, no secret.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function describe(): array
    {
        $this->expire();
        $run = $this->store->load();
        if (null === $run) {
            return [
                'status' => 'idle',
                'available' => !$this->cloudMode(),
                'outsideWebRoot' => $this->storage->outsideWebRoot(),
            ];
        }
        $status = $run->status;
        $error = null;
        if (ExportRun::RUNNING === $run->status) {
            $last = $this->runs->latest(ExportJob::TYPE);
            $lastError = null !== $last && JobStatus::SUCCESS !== $last->status ? $last->lastError : null;
            $error = '' === (string) $lastError ? null : $lastError;
            $status = $this->openJobs() > 0 ? ExportRun::RUNNING : 'failed';
            if ('failed' === $status && null === $error) {
                $error = 'The export stopped before it finished.';
            }
        }
        $collections = [];
        foreach ($run->collections as $collection) {
            $collections[$collection->name] = [
                'count' => $collection->count,
                'expected' => $collection->expected,
                'complete' => $collection->complete(),
            ];
        }
        $package = null;
        if (ExportRun::DONE === $run->status && null !== $run->package && null !== $run->finishedAt) {
            $package = [
                'file' => $run->file,
                'size' => $run->package['size'],
                'sha256' => $run->package['sha256'],
                'createdAt' => Manifest::time($run->finishedAt),
                'expiresAt' => Manifest::time($run->finishedAt + self::KEEP_MS),
            ];
        }
        $total = $run->stepsTotal($this->steps->batchSize());

        return [
            'status' => $status,
            'available' => !$this->cloudMode(),
            'outsideWebRoot' => $this->storage->outsideWebRoot(),
            'id' => $run->id,
            'startedAt' => Manifest::time($run->startedAt),
            'finishedAt' => null === $run->finishedAt ? null : Manifest::time($run->finishedAt),
            'step' => $run->step,
            'progress' => ['done' => min($run->stepsDone, $total), 'total' => $total],
            'collections' => (object) $collections,
            'warnings' => $run->warnings,
            'error' => $error,
            'package' => $package,
        ];
    }

    /**
     * The package's file name: `quelora-export-<site host>-<YYYYMMDD-HHMMSS>.zip` (UTC).
     */
    public static function fileName(string $host, int $milliseconds): string
    {
        $host = strtolower((string) preg_replace('/[^A-Za-z0-9.-]+/', '-', $host));
        $host = trim($host, '.-');

        return 'quelora-export-' . ('' === $host ? 'site' : substr($host, 0, 100)) . '-'
            . gmdate('Ymd-His', (int) floor($milliseconds / 1000)) . '.zip';
    }

    private function cloudMode(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    /**
     * Export jobs that wait or run.
     *
     * @throws DatabaseError
     */
    private function openJobs(): int
    {
        $counts = $this->jobs->countByStatus(ExportJob::TYPE);

        return $counts[JobStatus::PENDING] + $counts[JobStatus::RUNNING];
    }
}
