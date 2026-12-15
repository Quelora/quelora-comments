<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use JsonException;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Export\Manifest;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Infrastructure\Settings\ClientId;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

/**
 * The import of a package exported from Quelora Cloud (stage 5.8, specs/migration-format.md "Import";
 * specs/cloud-mode.md §6.5, the way back), as the routes and WP-CLI drive it:
 *
 * 1. begin() and append(): the package arrives in slices into the protected import folder (ExportStorage::forImports(),
 *    the export's rules: random folder, deny files, optional folder outside the web root); WP-CLI copies a file
 *    (copyFrom()); or beginFetch(): the site downloads the package Quelora Cloud makes for it (CloudFetch) into the
 *    same folder, then checks it.
 * 2. check(): the manifest is read and checked (format, version, direction, `site.cid`); then `cloud-import` jobs
 *    extract each file and check its SHA-256 and count. A package that fails is refused, nothing kept.
 * 3. The run is `ready`: describe() shows what stays behind in the cloud (`manifest.excluded`, enterprise data
 *    included) and the warnings. Nothing is written to the community tables until confirm().
 * 4. confirm(): the import runs on the queue, one step per job (ImportSteps), resumable from its last step; a step
 *    that fails is retried by the queue, then by retry().
 *
 * One import at a time; refused while the site moves to Quelora Cloud (mode `migrating`). An upload, a checked package
 * or a refusal left alone for seven days is removed by the next status read.
 */
final class CloudImport
{
    /** The largest package: a ZIP without ZIP64. */
    public const MAX_SIZE = 4_294_967_295;

    /** The largest slice of an upload. */
    public const MAX_CHUNK = 8_388_608;

    /** How long an upload, a checked package or a refusal is kept unattended. */
    public const KEEP_MS = 7 * 86_400_000;

    /** The manifest's largest size. */
    private const MANIFEST_BYTES = 1_048_576;

    /** @var Closure(): bool */
    private Closure $hasCommunityData;

    /** @var Closure(): bool */
    private Closure $registrationOpen;

    /** @var Closure(): int */
    private Closure $maxChunk;

    /**
     * @param ImportRunStore     $store            The current import.
     * @param ImportSteps        $steps            The steps.
     * @param ExportStorage      $storage          The import's files.
     * @param CloudMode          $mode             The site's mode.
     * @param ClientId           $clientId         The site's `cid` (a site without data of its own takes the
     *                                             package's).
     * @param Closure(): bool    $hasCommunityData Whether the site has comments or profiles.
     * @param Closure(): bool    $registrationOpen Whether visitors may register (the default for the accounts the
     *                                             import creates).
     * @param JobQueue           $queue            Receives the jobs.
     * @param JobScheduler       $scheduler        Runs the queue soon.
     * @param JobRepository      $jobs             The jobs' state.
     * @param JobLogQuery        $runs             The last job's error.
     * @param ObjectIdGenerator  $ids              The run's id.
     * @param Clock              $clock            Times.
     * @param (Closure(): int)|null $maxChunk      The largest slice the server takes (upload_max_filesize,
     *                                             post_max_size), at most MAX_CHUNK.
     */
    public function __construct(
        private ImportRunStore $store,
        private ImportSteps $steps,
        private ExportStorage $storage,
        private CloudMode $mode,
        private ClientId $clientId,
        Closure $hasCommunityData,
        Closure $registrationOpen,
        private JobQueue $queue,
        private JobScheduler $scheduler,
        private JobRepository $jobs,
        private JobLogQuery $runs,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        ?Closure $maxChunk = null
    ) {
        $this->hasCommunityData = $hasCommunityData;
        $this->registrationOpen = $registrationOpen;
        $this->maxChunk = $maxChunk ?? static fn (): int => self::MAX_CHUNK;
    }

    /**
     * Starts an upload of `$size` bytes, discarding the previous import's files and report.
     *
     * @throws ImportRefused MIGRATING, RUNNING, INVALID_SIZE, TOO_LARGE.
     * @throws ExportFailure When the folder cannot be created.
     * @throws DatabaseError
     */
    public function begin(int $size, string $name): ImportRun
    {
        $this->refuseWhileBusy();
        if ($size < 1) {
            throw ImportRefused::because(ImportRefused::INVALID_SIZE);
        }
        if ($size > self::MAX_SIZE) {
            throw ImportRefused::because(ImportRefused::TOO_LARGE);
        }
        $this->discard();
        $run = new ImportRun(
            $this->ids->generate(),
            ImportRun::UPLOADING,
            $this->clock->milliseconds(),
            $this->storage->newDirectory(),
            self::displayName($name),
            $size
        );
        $this->store->save($run);

        return $run;
    }

    /**
     * Starts a download of the package Quelora Cloud makes for the site (CloudFetch), discarding the previous import's
     * files and report: the run waits in `fetching` until the file is in and its SHA-256 verified, then is checked as
     * an upload is.
     *
     * @param int $userId Who brings the data back (0 for WP-CLI).
     * @throws ImportRefused MIGRATING, RUNNING.
     * @throws ExportFailure When the folder cannot be created.
     * @throws DatabaseError
     */
    public function beginFetch(int $userId): ImportRun
    {
        $this->refuseWhileBusy();
        $this->discard();
        $run = new ImportRun(
            $this->ids->generate(),
            ImportRun::FETCHING,
            $this->clock->milliseconds(),
            $this->storage->newDirectory(),
            'quelora-cloud.zip',
            0
        );
        $run->fetch = ['phase' => 'export', 'exportId' => null, 'sha256' => '', 'by' => $userId, 'problem' => null];
        $this->store->save($run);

        return $run;
    }

    /**
     * Writes a slice at `$offset` (a slice sent again after a lost answer is written over itself).
     *
     * @throws ImportRefused NOT_UPLOADING, CHUNK_TOO_LARGE, INVALID_OFFSET.
     * @throws ExportFailure
     */
    public function append(int $offset, string $data): ImportRun
    {
        $run = $this->store->load();
        if (null === $run || ImportRun::UPLOADING !== $run->status) {
            throw ImportRefused::because(ImportRefused::NOT_UPLOADING);
        }
        $length = strlen($data);
        if ($length > self::MAX_CHUNK) {
            throw ImportRefused::because(ImportRefused::CHUNK_TOO_LARGE);
        }
        if ($offset < 0 || $offset > $run->received || $offset + $length > $run->size) {
            throw ImportRefused::because(ImportRefused::INVALID_OFFSET);
        }
        $this->storage->append($run->directory, ImportSteps::PACKAGE, $offset, $data);
        $run->received = $offset + $length;
        $this->store->save($run);

        return $run;
    }

    /**
     * WP-CLI: the package is a file on the server; it is copied into the import folder.
     *
     * @throws ImportRefused
     * @throws ExportFailure
     * @throws DatabaseError
     */
    public function copyFrom(string $path): ImportRun
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if (false === $size) {
            throw ImportRefused::because(ImportRefused::UNREADABLE);
        }
        $run = $this->begin($size, basename($path));
        // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local copy into the plugin's own protected folder.
        if (!@copy($path, $this->storage->path($run->directory, ImportSteps::PACKAGE))) {
            throw ExportFailure::because('A package file cannot be written.');
        }
        $run->received = $size;
        $this->store->save($run);

        return $run;
    }

    /**
     * Reads and checks the manifest, then queues the check of each file. A package the manifest refuses is removed
     * and the run says why (`refused`).
     *
     * @throws ImportRefused NOT_UPLOADING, UPLOAD_INCOMPLETE, MIGRATING, RUNNING.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function check(): ImportRun
    {
        $run = $this->store->load();
        if (null === $run || ImportRun::UPLOADING !== $run->status) {
            throw ImportRefused::because(ImportRefused::NOT_UPLOADING);
        }
        if ($run->received < $run->size) {
            throw ImportRefused::because(ImportRefused::UPLOAD_INCOMPLETE);
        }
        if (CloudMode::MIGRATING === $this->mode->current()) {
            throw ImportRefused::because(ImportRefused::MIGRATING);
        }
        try {
            $zip = new ZipReader($this->storage->path($run->directory, ImportSteps::PACKAGE));
            $manifest = PackageManifest::parse($zip->read(PackageManifest::FILE, self::MANIFEST_BYTES));
            foreach ($this->steps->files($manifest) as $file) {
                if (!$zip->has($file)) {
                    throw new InvalidPackage('missing_file', "The package has no {$file}, which its manifest lists.");
                }
            }
            if ($this->otherSite($manifest)) {
                throw new InvalidPackage('cid_mismatch', ImportMessages::text(ImportRefused::CID_MISMATCH));
            }
        } catch (InvalidPackage $invalid) {
            $this->refuse($run, $invalid);

            return $run;
        }
        $run->manifest = $manifest;
        $run->status = ImportRun::CHECKING;
        $run->step = ImportSteps::STEP_EXTRACT;
        $run->index = 0;
        $this->store->save($run);
        $this->scheduler->runSoon($this->queue->enqueue(ImportJob::TYPE, ImportJob::payload($run->id)));

        return $run;
    }

    /**
     * Confirms a checked package: the import starts.
     *
     * @param string|null $users  `create` (accounts for the members no account matches) or `unlinked`; null takes
     *                            the site's registration setting, and is refused when visitors may not register.
     * @param bool        $switch Whether the import ends by switching to local mode (in cloud mode only).
     * @throws ImportRefused NOT_READY, MIGRATING, INVALID_USERS, USERS_CHOICE_NEEDED, CID_MISMATCH.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function confirm(?string $users, bool $switch = true): ImportRun
    {
        $run = $this->store->load();
        if (null === $run || ImportRun::READY !== $run->status || null === $run->manifest) {
            throw ImportRefused::because(ImportRefused::NOT_READY);
        }
        if (CloudMode::MIGRATING === $this->mode->current()) {
            throw ImportRefused::because(ImportRefused::MIGRATING);
        }
        if (null === $users) {
            if (!($this->registrationOpen)()) {
                throw ImportRefused::because(ImportRefused::USERS_CHOICE_NEEDED);
            }
            $users = ImportRun::USERS_CREATE;
        }
        if (!in_array($users, [ImportRun::USERS_CREATE, ImportRun::USERS_UNLINKED], true)) {
            throw ImportRefused::because(ImportRefused::INVALID_USERS);
        }
        if ($this->otherSite($run->manifest)) {
            throw ImportRefused::because(ImportRefused::CID_MISMATCH);
        }
        if ($run->manifest->cid !== $this->clientId->current()) {
            // A site without community data of its own becomes the package's site (decision D99's rule).
            $this->clientId->adopt($run->manifest->cid);
        }
        $run->status = ImportRun::IMPORTING;
        $run->step = ImportSteps::STEP_SETTINGS;
        $run->index = 0;
        $run->phase = '';
        $run->cursor = '';
        $run->options = ['users' => $users, 'switch' => $switch];
        $run->confirmedAt = $this->clock->milliseconds();
        $this->store->save($run);
        $this->scheduler->runSoon($this->queue->enqueue(ImportJob::TYPE, ImportJob::payload($run->id)));

        return $run;
    }

    /**
     * Runs the next step of the import (the job's work) and queues the one after; nothing when the import was
     * cancelled or replaced meanwhile.
     *
     * @throws ExportFailure When a file cannot be read; the queue retries the job.
     * @throws DatabaseError
     * @throws JsonException
     * @throws UnknownJobType
     */
    public function continue(string $runId): void
    {
        $run = $this->store->load();
        if (null === $run || $run->id !== $runId || !$run->working()) {
            return;
        }
        try {
            $this->steps->step($run);
        } catch (InvalidPackage $invalid) {
            $this->refuse($run, $invalid);
            return;
        }
        $current = $this->store->load();
        if (null === $current || $current->id !== $runId) {
            return;
        }
        $this->store->save($run);
        if ($run->working()) {
            $this->queue->enqueue(ImportJob::TYPE, ImportJob::payload($run->id));
        }
    }

    /**
     * Queues a stopped check or import again from where it stopped; false when none waits.
     *
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function retry(): bool
    {
        $run = $this->store->load();
        if (null === $run || !$run->working() || $this->openJobs() > 0) {
            return false;
        }
        $this->scheduler->runSoon($this->queue->enqueue(ImportJob::TYPE, ImportJob::payload($run->id)));

        return true;
    }

    /**
     * Forgets the import and removes its files: an upload, a checked package, a refusal, a finished import's report,
     * or an import that stopped (what it wrote stays; importing the package again completes it).
     *
     * @throws ImportRefused RUNNING while a job of it waits or runs; NO_IMPORT when there is none.
     * @throws DatabaseError
     */
    public function cancel(): void
    {
        $run = $this->store->load();
        if (null === $run) {
            throw ImportRefused::because(ImportRefused::NO_IMPORT);
        }
        if ($run->working() && $this->openJobs() > 0) {
            throw ImportRefused::because(ImportRefused::RUNNING);
        }
        $this->discard();
    }

    /**
     * Removes an upload, a checked package or a refusal left alone for KEEP_MS.
     */
    public function expire(): void
    {
        $run = $this->store->load();
        $idle = [ImportRun::UPLOADING, ImportRun::READY, ImportRun::REFUSED, ImportRun::FETCHING];
        if (
            null !== $run && in_array($run->status, $idle, true)
            && $this->clock->milliseconds() - $run->startedAt >= self::KEEP_MS
        ) {
            $this->discard();
        }
    }

    /**
     * The import as the Cloud tab and WP-CLI show it.
     *
     * `status`: `idle`, `fetching` (the package of Quelora Cloud is being made and downloaded: `fetch` says where),
     * `uploading`, `checking`, `ready`, `importing`, `done`, `refused`, or `failed` (a check or an import stopped
     * after its retries: retry or cancel). Once the manifest is read: the package (`cid`, `createdAt`,
     * `collections` with their counts), what stays behind in the cloud (`excluded`: documents by collection, and
     * `fields`), the package's `warnings`, the collections it has that the plugin does not import (`notImported`),
     * and the users choice (`users.registration`, `users.choiceNeeded`). At the end, the `report`. No path, no secret.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function describe(): array
    {
        $this->expire();
        $run = $this->store->load();
        $base = [
            'available' => CloudMode::MIGRATING !== $this->mode->current(),
            'fetchAvailable' => CloudMode::CLOUD === $this->mode->current(),
            'outsideWebRoot' => $this->storage->outsideWebRoot(),
            'maxChunk' => min(self::MAX_CHUNK, max(1, ($this->maxChunk)())),
        ];
        if (null === $run) {
            return ['status' => 'idle'] + $base;
        }
        $status = $run->status;
        $error = null;
        if ($run->working()) {
            $last = $this->runs->latest(ImportJob::TYPE);
            $lastError = null !== $last && JobStatus::SUCCESS !== $last->status ? $last->lastError : null;
            $error = '' === (string) $lastError ? null : $lastError;
            if (0 === $this->openJobs()) {
                $status = 'failed';
                $error ??= 'The import stopped before it finished.';
            }
        }
        $manifest = $run->manifest;
        $total = max($run->stepsDone, $this->steps->total($run));
        $registration = ($this->registrationOpen)();

        return ['status' => $status] + $base + [
            'id' => $run->id,
            'file' => $run->file,
            'size' => $run->size,
            'received' => $run->received,
            'startedAt' => Manifest::time($run->startedAt),
            'confirmedAt' => null === $run->confirmedAt ? null : Manifest::time($run->confirmedAt),
            'importedAt' => null === $run->importedAt ? null : Manifest::time($run->importedAt),
            'finishedAt' => null === $run->finishedAt ? null : Manifest::time($run->finishedAt),
            'step' => $run->step,
            'progress' => ['done' => $run->stepsDone, 'total' => $total],
            'package' => null === $manifest ? null : [
                'cid' => $manifest->cid,
                'siteUrl' => $manifest->siteUrl,
                'createdAt' => Manifest::time($manifest->createdAt),
                'schemaVersion' => $manifest->schemaVersion,
                'generator' => $manifest->generator,
                'collections' => (object) array_map(
                    static fn (array $entry): int => $entry['count'],
                    $manifest->collections + $manifest->directories
                ),
                'adoptsCid' => $manifest->cid !== $this->clientId->current(),
            ],
            'excluded' => null === $manifest ? null : [
                'collections' => (object) $manifest->excluded,
                'fields' => $manifest->fields,
            ],
            'warnings' => null === $manifest ? [] : $manifest->warnings,
            'notImported' => null === $manifest ? [] : $this->steps->notImported($manifest),
            'users' => [
                'registration' => $registration,
                'choiceNeeded' => !$registration,
                'choice' => $run->options['users'] ?? null,
            ],
            'switch' => $run->options['switch'] ?? null,
            'problem' => $run->problem,
            'fetch' => $this->describeFetch($run),
            'error' => $error,
            'report' => [] === $run->report ? null : $run->report,
        ];
    }

    /**
     * The download from Quelora Cloud as shown: its phase, the cloud's export, the problem it stopped with, and
     * whether its jobs stopped (`stopped`, with the last job's `error`). Null for an upload.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    private function describeFetch(ImportRun $run): ?array
    {
        $fetch = $run->fetch;
        if (null === $fetch) {
            return null;
        }
        $fetching = ImportRun::FETCHING === $run->status;
        $problem = is_array($fetch['problem'] ?? null) ? $fetch['problem'] : null;
        $stopped = false;
        $error = null;
        if ($fetching && null === $problem) {
            $counts = $this->jobs->countByStatus(CloudFetchJob::TYPE);
            if (0 === $counts[JobStatus::PENDING] + $counts[JobStatus::RUNNING]) {
                $stopped = true;
                $last = $this->runs->latest(CloudFetchJob::TYPE);
                $error = null !== $last && JobStatus::SUCCESS !== $last->status && '' !== (string) $last->lastError
                    ? $last->lastError
                    : 'The download stopped before it finished.';
            }
        }

        return [
            'phase' => $fetching ? ($fetch['phase'] ?? null) : 'done',
            'exportId' => $fetch['exportId'] ?? null,
            'sha256' => $fetch['sha256'] ?? '',
            'problem' => $problem,
            'stopped' => $stopped,
            'error' => $error,
        ];
    }

    /**
     * Whether the package is another site's and this one has community data of its own (then it is refused; a site
     * without any takes the package's `cid`).
     */
    private function otherSite(PackageManifest $manifest): bool
    {
        return $manifest->cid !== $this->clientId->current() && ($this->hasCommunityData)();
    }

    /**
     * @throws ImportRefused MIGRATING while the site moves to Quelora Cloud, RUNNING while an import's job is open.
     * @throws DatabaseError
     */
    private function refuseWhileBusy(): void
    {
        if (CloudMode::MIGRATING === $this->mode->current()) {
            throw ImportRefused::because(ImportRefused::MIGRATING);
        }
        $run = $this->store->load();
        if (null !== $run && $run->working() && $this->openJobs() > 0) {
            throw ImportRefused::because(ImportRefused::RUNNING);
        }
    }

    /**
     * The run is refused: its files go, the reason stays.
     */
    private function refuse(ImportRun $run, InvalidPackage $invalid): void
    {
        $this->storage->remove($run->directory);
        $run->status = ImportRun::REFUSED;
        $run->problem = ['code' => $invalid->reason, 'message' => $invalid->getMessage()];
        $run->finishedAt = $this->clock->milliseconds();
        $this->store->save($run);
    }

    /**
     * Forgets the current import and its files.
     */
    private function discard(): void
    {
        $run = $this->store->load();
        if (null !== $run) {
            $this->storage->remove($run->directory);
            $this->store->clear();
        }
    }

    /**
     * Import jobs that wait or run.
     *
     * @throws DatabaseError
     */
    private function openJobs(): int
    {
        $counts = $this->jobs->countByStatus(ImportJob::TYPE);

        return $counts[JobStatus::PENDING] + $counts[JobStatus::RUNNING];
    }

    /**
     * The file name as shown: printable characters, at most 190.
     */
    private static function displayName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '', $name));

        return '' === $name ? 'package.zip' : mb_substr($name, 0, 190);
    }
}
