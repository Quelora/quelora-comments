<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads the plugin's own package file in slices.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * Sends the migration's package to Quelora Cloud and follows the cloud's import of it (specs/cloud-mode.md §6.5
 * step 4, the cloud routes of §7 "Migration upload"), one stretch per job (PackageUploadJob):
 *
 * 1. `POST /client/:cid/migration/imports {size, sha256}` opens the cloud's import, or finds the one of the same
 *    package: `done` (`duplicate`: nothing is sent again), `receiving` (the upload continues from the cloud's
 *    `received`), or importing. Another package's import that imports is waited for. Another package's upload that
 *    is `receiving` or `queued` (an abandoned upload of an older export) stops the upload with `import_running` and
 *    the import as `blocking`: only an administrator cancels it, by starting again with its id (`cancel`), and the
 *    cloud removes it by itself after `TENANT_IMPORT_ABANDONED_DAYS`.
 * 2. `PUT …/imports/:id/chunk?offset=N`: slices of at most 8 MiB from the cloud's `received`, at most SLICES per job
 *    and none started after the runner's deadline. A slice whose answer was lost is sent again at the same offset,
 *    which the cloud writes over itself, so a retry never duplicates; a gap the cloud reports (`offset_mismatch`,
 *    with its `received`; 0 when it lost the file) resumes from what it holds; an import it no longer has
 *    (`import_not_found`) is opened again.
 * 3. `POST …/imports/:id/complete` (202 `queued`, `importing`, or `refused` by the manifest; 422 `checksum`: the
 *    cloud refused what it received, and the next start sends the package whole), then `GET …/imports/:id` until
 *    the import is final (the cloud checks every file in the background). `done` is the hand-over: the record keeps
 *    the package's SHA-256, size, the cloud's import id and its report.
 *
 * A cloud that does not answer (timeout, 429, 5xx) makes the job try again later (RetryLater) from where the record
 * says. A refusal stops the upload with the cloud's code (`tenant_suspended`, `tenant_read_only`, `too_large`,
 * `tenant_not_found`, a refused key, …), and so does a cloud import that is `refused` or `failed`, with its
 * `problem.code`; starting the upload again (CloudMigration::upload()) goes on from what the cloud holds.
 */
final class PackageUploader
{
    /** The largest slice the cloud takes. */
    public const SLICE = 8_388_608;

    /** Slices one job sends at most. */
    public const SLICES = 4;

    /** Seconds to wait for the answer to one slice. */
    public const SLICE_TIMEOUT = 60.0;

    /** Milliseconds between two reads of an import the cloud is running. */
    public const FOLLOW_DELAY_MS = 10_000;

    /** Milliseconds before asking again when the cloud imports another package of the site. */
    public const BUSY_DELAY_MS = 60_000;

    /** The cloud's import states that are over. */
    private const FINAL = ['done', 'failed', 'refused', 'cancelled'];

    /** @var Closure(): ?CloudClient */
    private Closure $client;

    /** @var Closure(): ?string */
    private Closure $packagePath;

    /**
     * @param MigrationStore              $store       The migration's record, where the upload is kept.
     * @param CloudMode                   $mode        The site's mode (the upload is part of a move in progress).
     * @param Closure(): ?CloudClient     $client      The client of the saved connection; null when there is none.
     * @param Closure(): ?string          $packagePath The migration's package on the server; null when none is ready.
     * @param Clock                       $clock       Times.
     * @param int                         $slice       Bytes per slice (smaller in tests).
     * @param int                         $followDelay Milliseconds between two reads of a running cloud import.
     */
    public function __construct(
        private MigrationStore $store,
        private CloudMode $mode,
        Closure $client,
        Closure $packagePath,
        private Clock $clock,
        private int $slice = self::SLICE,
        private int $followDelay = self::FOLLOW_DELAY_MS
    ) {
        $this->client = $client;
        $this->packagePath = $packagePath;
    }

    /**
     * Moves the upload of a migration on as far as one job may; returns the milliseconds before the next job, or null
     * when nothing more is to be done (the upload is over, or it is not this migration's any more).
     *
     * @throws RetryLater When the cloud did not answer; what was sent is recorded.
     */
    public function advance(string $migrationId, Deadline $deadline): ?int
    {
        $state = $this->store->load();
        $upload = $state?->upload;
        if (
            null === $state || $state->id !== $migrationId || null === $upload
            || UploadRecord::RUNNING !== $upload['status']
        ) {
            return null;
        }
        if (CloudMode::MIGRATING !== $this->mode->current() || $state->exportId !== $upload['exportId']) {
            $this->stop($state, UploadRecord::FAILED, MigrationRefused::NOT_MIGRATING, '');

            return null;
        }
        $path = ($this->packagePath)();
        if (null !== $path) {
            clearstatcache(true, $path);
        }
        if (null === $path || !is_file($path) || filesize($path) !== $upload['size']) {
            $this->stop($state, UploadRecord::FAILED, MigrationRefused::EXPORT_MISSING, '');

            return null;
        }
        $client = ($this->client)();
        if (null === $client || null === $client->connection()->siteKey) {
            $this->stop($state, UploadRecord::FAILED, CloudMigration::SITE_KEY_MISSING, '');

            return null;
        }

        try {
            return $this->run($state, $client, $path, $deadline);
        } catch (CloudFailure $failure) {
            if (CloudFailure::UNAVAILABLE === $failure->kind) {
                $this->store->save($state);
                throw new RetryLater(1000 * (int) $failure->retryAfter, $failure);
            }
            $this->stop($state, UploadRecord::FAILED, $failure->refusalCode(), $failure->cloudMessage);

            return null;
        }
    }

    /**
     * The upload's stretch: the phases one after the other until the job's share is spent or the upload waits.
     *
     * @throws CloudFailure
     */
    private function run(MigrationState $state, CloudClient $client, string $path, Deadline $deadline): ?int
    {
        $sent = 0;
        for (;;) {
            $upload = (array) $state->upload;
            if (UploadRecord::RUNNING !== $upload['status']) {
                $this->store->save($state);

                return null;
            }
            switch ($upload['phase']) {
                case UploadRecord::PHASE_OPEN:
                    $wait = $this->open($state, $client);
                    if (null !== $wait) {
                        $this->store->save($state);

                        return $wait;
                    }
                    break;
                case UploadRecord::PHASE_SEND:
                    if ($sent >= self::SLICES || ($sent > 0 && $deadline->passed())) {
                        $this->store->save($state);

                        return 0;
                    }
                    $this->send($state, $client, $path);
                    ++$sent;
                    $this->store->save($state);
                    break;
                case UploadRecord::PHASE_COMPLETE:
                    $this->complete($state, $client);
                    break;
                default:
                    $this->apply($state, $this->read($client, (string) $upload['importId']));
                    $current = (array) $state->upload;
                    $following = UploadRecord::PHASE_FOLLOW === $current['phase'];
                    if (UploadRecord::RUNNING === $current['status'] && $following) {
                        $this->store->save($state);

                        return $this->followDelay;
                    }
            }
        }
    }

    /**
     * Opens the cloud's import of the package, or finds the one under way; returns a delay when the cloud imports
     * another package of the site first, or 0 (the next job) after cancelling another package's abandoned upload.
     *
     * @throws CloudFailure
     */
    private function open(MigrationState $state, CloudClient $client): ?int
    {
        $upload = (array) $state->upload;
        try {
            $answer = $client->dashboard(
                'POST',
                $this->base($client),
                ['size' => $upload['size'], 'sha256' => $upload['sha256']]
            );
        } catch (CloudFailure $failure) {
            if ('import_running' !== $failure->cloudCode) {
                throw $failure;
            }
            $other = $failure->details['import']
                ?? $client->dashboard('GET', $this->base($client), null, ['latest' => '1'])->body['import'] ?? null;
            if (!is_array($other) || !is_string($other['id'] ?? null)) {
                return $this->followDelay;
            }
            if (($other['sha256'] ?? null) === $upload['sha256']) {
                $this->apply($state, $other);

                return null;
            }
            if (!in_array($other['status'] ?? null, ['receiving', 'queued'], true)) {
                // Another package that the cloud imports: it ends by itself.
                return self::BUSY_DELAY_MS;
            }
            if (($upload['cancel'] ?? null) === $other['id']) {
                try {
                    $client->dashboard('DELETE', $this->base($client) . '/' . rawurlencode($other['id']));
                } catch (CloudFailure $refused) {
                    if ('import_running' !== $refused->cloudCode) {
                        throw $refused;
                    }

                    // It started importing meanwhile: it ends by itself.
                    return self::BUSY_DELAY_MS;
                }
                $upload['cancel'] = null;
                $state->upload = $upload;

                return 0;
            }
            $upload['blocking'] = [
                'id' => $other['id'],
                'status' => (string) $other['status'],
                'size' => is_int($other['size'] ?? null) ? $other['size'] : 0,
                'received' => is_int($other['received'] ?? null) ? $other['received'] : 0,
                'updatedAt' => is_string($other['updatedAt'] ?? null) ? mb_substr($other['updatedAt'], 0, 40) : null,
            ];
            $state->upload = $upload;
            $this->fail($state, UploadRecord::FAILED, 'import_running', $failure->cloudMessage);

            return null;
        }
        $this->apply($state, self::import($answer->body));

        return null;
    }

    /**
     * Sends the next slice from what the cloud holds.
     *
     * @throws CloudFailure
     */
    private function send(MigrationState $state, CloudClient $client, string $path): void
    {
        $upload = (array) $state->upload;
        $offset = (int) $upload['received'];
        $length = min($this->slice, (int) $upload['size'] - $offset);
        $bytes = self::readSlice($path, $offset, $length);
        if (null === $bytes) {
            $this->fail($state, UploadRecord::FAILED, MigrationRefused::EXPORT_MISSING, '');

            return;
        }
        $id = (string) $upload['importId'];
        try {
            $answer = $client->upload(
                'PUT',
                $this->base($client) . '/' . rawurlencode($id) . '/chunk',
                ['offset' => $offset],
                $bytes,
                self::SLICE_TIMEOUT
            );
        } catch (CloudFailure $failure) {
            if ('offset_mismatch' === $failure->cloudCode) {
                if (!isset($failure->details['received'])) {
                    $this->apply($state, $this->read($client, $id));

                    return;
                }
                $upload['received'] = max(0, min((int) $upload['size'], $failure->details['received']));
                $upload['phase'] = $upload['received'] >= $upload['size']
                    ? UploadRecord::PHASE_COMPLETE
                    : UploadRecord::PHASE_SEND;
                $state->upload = $upload;

                return;
            }
            if (404 === $failure->status && 'tenant_not_found' !== $failure->cloudCode) {
                // The cloud no longer has the import (cancelled, or removed when abandoned): it starts again.
                $this->restart($state);

                return;
            }
            throw $failure;
        }
        $import = self::import($answer->body);
        if (is_int($import['received'] ?? null) && $import['received'] <= $offset) {
            $this->fail($state, UploadRecord::FAILED, 'unexpected_answer', 'The cloud did not take the slice.');

            return;
        }
        $this->apply($state, $import);
    }

    /**
     * Asks the cloud to check the complete package and queue its import.
     *
     * @throws CloudFailure
     */
    private function complete(MigrationState $state, CloudClient $client): void
    {
        $id = (string) ((array) $state->upload)['importId'];
        try {
            $answer = $client->dashboard('POST', $this->base($client) . '/' . rawurlencode($id) . '/complete', []);
        } catch (CloudFailure $failure) {
            if ('incomplete' === $failure->cloudCode) {
                $this->apply($state, $this->read($client, $id));

                return;
            }
            // 422 `checksum`: what the cloud received is not the package; it refused the import, and the next start
            // sends the package whole.
            throw $failure;
        }
        $this->apply($state, self::import($answer->body));
    }

    /**
     * The cloud's import.
     *
     * @return array<mixed>
     * @throws CloudFailure
     */
    private function read(CloudClient $client, string $id): array
    {
        return self::import($client->dashboard('GET', $this->base($client) . '/' . rawurlencode($id))->body);
    }

    /**
     * Takes what the cloud says of its import: where the upload continues, or how it ended.
     *
     * @param array<mixed> $import The cloud's import.
     */
    private function apply(MigrationState $state, array $import): void
    {
        $upload = (array) $state->upload;
        if (($import['sha256'] ?? null) !== $upload['sha256'] || !is_string($import['id'] ?? null)) {
            $this->fail($state, UploadRecord::FAILED, 'unexpected_answer', 'The cloud answered for another package.');

            return;
        }
        $status = (string) ($import['status'] ?? '');
        $upload['importId'] = $import['id'];
        $upload['received'] = is_int($import['received'] ?? null)
            ? max(0, min((int) $upload['size'], $import['received']))
            : (int) $upload['received'];
        $upload['cloud'] = [
            'status' => $status,
            'progress' => is_array($import['progress'] ?? null) ? self::progress($import['progress']) : null,
            'duplicate' => true === ($import['duplicate'] ?? false),
        ];
        $state->upload = $upload;
        if ('receiving' === $status) {
            $upload['phase'] = $upload['received'] >= $upload['size']
                ? UploadRecord::PHASE_COMPLETE
                : UploadRecord::PHASE_SEND;
            $state->upload = $upload;

            return;
        }
        if (!in_array($status, self::FINAL, true)) {
            $upload['phase'] = UploadRecord::PHASE_FOLLOW;
            $state->upload = $upload;

            return;
        }
        if ('done' === $status) {
            $this->done($state, CloudImportReport::of($import['report'] ?? null));

            return;
        }
        $problem = is_array($import['problem'] ?? null) ? $import['problem'] : [];
        $code = is_string($problem['code'] ?? null) && '' !== $problem['code'] ? $problem['code'] : $status;
        $message = is_string($problem['message'] ?? null) ? $problem['message'] : '';
        $this->fail($state, 'refused' === $status ? UploadRecord::REFUSED : UploadRecord::FAILED, $code, $message);
    }

    /**
     * The cloud holds the package's data: the upload is done and the hand-over recorded.
     *
     * @param array<string, mixed> $report
     */
    private function done(MigrationState $state, array $report): void
    {
        $upload = (array) $state->upload;
        $now = $this->clock->milliseconds();
        $upload['status'] = UploadRecord::DONE;
        $upload['finishedAt'] = $now;
        $upload['report'] = $report;
        $upload['problem'] = null;
        $state->upload = $upload;
        $state->handover = [
            'at' => $now,
            'by' => (int) $upload['by'],
            'file' => (string) $upload['file'],
            'size' => (int) $upload['size'],
            'sha256' => (string) $upload['sha256'],
            'importId' => (string) $upload['importId'],
            'report' => $report,
        ];
    }

    /**
     * The cloud lost the import: the upload opens a new one.
     */
    private function restart(MigrationState $state): void
    {
        $upload = (array) $state->upload;
        $upload['phase'] = UploadRecord::PHASE_OPEN;
        $upload['importId'] = null;
        $upload['received'] = 0;
        $state->upload = $upload;
    }

    /**
     * Ends the upload with a problem.
     */
    private function fail(MigrationState $state, string $status, string $code, string $message): void
    {
        $upload = (array) $state->upload;
        $upload['status'] = $status;
        $upload['finishedAt'] = $this->clock->milliseconds();
        $upload['problem'] = ['code' => $code, 'message' => mb_substr($message, 0, 500)];
        $state->upload = $upload;
    }

    /**
     * Ends the upload with a problem and saves it.
     */
    private function stop(MigrationState $state, string $status, string $code, string $message): void
    {
        $this->fail($state, $status, $code, $message);
        $this->store->save($state);
    }

    /**
     * The path of the tenant's imports.
     */
    private function base(CloudClient $client): string
    {
        return '/client/' . rawurlencode($client->connection()->cid) . '/migration/imports';
    }

    /**
     * The import of an answer's body.
     *
     * @param array<mixed> $body
     * @return array<mixed>
     */
    private static function import(array $body): array
    {
        return is_array($body['import'] ?? null) ? $body['import'] : [];
    }

    /**
     * The cloud's progress, typed.
     *
     * @param array<mixed> $progress
     * @return array{step: string, collection: string, done: int, total: int}
     */
    private static function progress(array $progress): array
    {
        return [
            'step' => is_string($progress['step'] ?? null) ? mb_substr($progress['step'], 0, 60) : '',
            'collection' => is_string($progress['collection'] ?? null) ? mb_substr($progress['collection'], 0, 60) : '',
            'done' => is_int($progress['done'] ?? null) ? $progress['done'] : 0,
            'total' => is_int($progress['total'] ?? null) ? $progress['total'] : 0,
        ];
    }

    /**
     * `$length` bytes of the file from `$offset`; null when they cannot be read.
     */
    private static function readSlice(string $path, int $offset, int $length): ?string
    {
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            return null;
        }
        try {
            if (0 !== fseek($handle, $offset)) {
                return null;
            }
            $bytes = '';
            while (strlen($bytes) < $length && !feof($handle)) {
                $chunk = fread($handle, $length - strlen($bytes));
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                $bytes .= $chunk;
            }
        } finally {
            fclose($handle);
        }

        return strlen($bytes) === $length ? $bytes : null;
    }
}
