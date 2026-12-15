<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Http\CloudClient;
use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages are codes, never output.

/**
 * "Bring the data back from Quelora Cloud" (specs/cloud-mode.md §6.5, the way back; specs/migration-format.md
 * "Import" step 1): in cloud mode the site asks the cloud for its tenant export and downloads it into the import
 * folder, then the import goes on as for an uploaded package (check, the administrator's mandatory confirmation,
 * import, switch to local mode). One stretch per job (CloudFetchJob):
 *
 * 1. `POST /client/:cid/migration/exports` starts the cloud's export (or answers the one running); `GET …/exports/:id`
 *    until it is `done`, with the package's size and SHA-256.
 * 2. `GET …/exports/:id/package` with `Range` and `If-Range` (the export's SHA-256, its `ETag`: a package that
 *    changed comes whole and stops the download, `package_changed`), at most SLICE bytes a request and SLICES a job,
 *    none started after the runner's deadline, each written at its offset (ExportStorage::append(): a slice fetched
 *    again overwrites itself, so a retry never duplicates) from the bytes the site holds. The import folder's
 *    protections and 4 GiB limit are the upload's (CloudImport::MAX_SIZE).
 * 3. The whole file's SHA-256 must be the cloud's: otherwise the file is removed and the run refused (`checksum`).
 *    Then CloudImport::check().
 *
 * A cloud that does not answer makes the job try again later (RetryLater); a refusal stops the download with the
 * cloud's code, and retry() goes on from the bytes held, or asks for a new export when the package is gone
 * (`package_not_available`: expired after `TENANT_EXPORT_RETENTION_HOURS`) or changed.
 */
final class CloudFetch
{
    /** Bytes per request: under the HTTP layer's cap on an answer's size (WordPressRemoteHttp, 4 MiB). */
    public const SLICE = 4_194_304;

    /** Requests one job makes at most. */
    public const SLICES = 8;

    /** Seconds to wait for one slice. */
    public const SLICE_TIMEOUT = 60.0;

    /** Milliseconds between two reads of an export the cloud is making. */
    public const FOLLOW_DELAY_MS = 10_000;

    /** The cloud's export states that are over without a package. */
    private const ENDED = ['failed', 'expired', 'cancelled'];

    /** The download's refusals after which a retry asks for a new export. */
    private const GONE = ['package_not_available', 'export_not_found', 'package_changed'];

    /** What export() answers once the cloud's package is ready to download. */
    private const READY = -1;

    /** @var Closure(): ?CloudClient */
    private Closure $client;

    /** @var Closure(int): ImportRun */
    private Closure $begin;

    /** @var Closure(): void */
    private Closure $check;

    /** @var Closure(string): void */
    private Closure $queue;

    /** @var Closure(): bool */
    private Closure $running;

    /**
     * @param ImportRunStore              $store       The current import.
     * @param ExportStorage               $storage     The import folder.
     * @param CloudMode                   $mode        The site's mode.
     * @param Closure(): ?CloudClient     $client      The client of the saved connection; null without one.
     * @param Closure(int): ImportRun     $begin       Starts the run (CloudImport::beginFetch()).
     * @param Closure(): void             $check       Checks the downloaded package (CloudImport::check()).
     * @param Closure(string): void       $queue       Queues the first job of a run and asks the queue to run soon.
     * @param Closure(): bool             $running     Whether a job of the download waits or runs.
     * @param Clock                       $clock       Times.
     * @param int                         $slice       Bytes per request (smaller in tests).
     * @param int                         $followDelay Milliseconds between two reads of the cloud's export.
     */
    public function __construct(
        private ImportRunStore $store,
        private ExportStorage $storage,
        private CloudMode $mode,
        Closure $client,
        Closure $begin,
        Closure $check,
        Closure $queue,
        Closure $running,
        private Clock $clock,
        private int $slice = self::SLICE,
        private int $followDelay = self::FOLLOW_DELAY_MS
    ) {
        $this->client = $client;
        $this->begin = $begin;
        $this->check = $check;
        $this->queue = $queue;
        $this->running = $running;
    }

    /**
     * Starts bringing the data back: a new run, which replaces the previous import's files and report.
     *
     * @param int $userId Who asks (0 for WP-CLI).
     * @throws ImportRefused NOT_CLOUD, NOT_CONNECTED, FETCH_RUNNING, RUNNING, MIGRATING.
     * @throws ExportFailure When the folder cannot be created.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function start(int $userId): ImportRun
    {
        if (CloudMode::CLOUD !== $this->mode->current()) {
            throw ImportRefused::because(ImportRefused::NOT_CLOUD);
        }
        $client = ($this->client)();
        if (null === $client || null === $client->connection()->siteKey) {
            throw ImportRefused::because(ImportRefused::NOT_CONNECTED);
        }
        if (($this->running)()) {
            throw ImportRefused::because(ImportRefused::FETCH_RUNNING);
        }
        $run = ($this->begin)($userId);
        ($this->queue)($run->id);

        return $run;
    }

    /**
     * Goes on with a download that stopped (a refusal, or its jobs ran out of attempts) from the bytes the site holds;
     * false when none waits.
     *
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function retry(): bool
    {
        $run = $this->store->load();
        if (null === $run || ImportRun::FETCHING !== $run->status || null === $run->fetch || ($this->running)()) {
            return false;
        }
        $fetch = $run->fetch;
        $gone = in_array($fetch['problem']['code'] ?? null, self::GONE, true);
        $fetch['problem'] = null;
        if ($gone || 'download' !== ($fetch['phase'] ?? null)) {
            // An export that ended without a package, or whose package is gone, is not asked for again: a new one
            // starts, and the download with it.
            $fetch['exportId'] = null;
            $fetch['phase'] = 'export';
            $fetch['sha256'] = '';
            $run->size = 0;
            $run->received = 0;
        }
        $run->fetch = $fetch;
        $this->store->save($run);
        ($this->queue)($run->id);

        return true;
    }

    /**
     * Moves the download of a run on as far as one job may; returns the milliseconds before the next job, or null
     * when nothing more is to be done here (the package is in and checked, the download stopped, or the run is gone).
     *
     * @throws RetryLater When the cloud did not answer; what was downloaded is kept.
     * @throws ExportFailure When the file cannot be written; the queue tries again.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function advance(string $runId, Deadline $deadline): ?int
    {
        $run = $this->store->load();
        if (
            null === $run || $run->id !== $runId || ImportRun::FETCHING !== $run->status || null === $run->fetch
            || null !== ($run->fetch['problem'] ?? null)
        ) {
            return null;
        }
        $client = ($this->client)();
        if (null === $client || null === $client->connection()->siteKey) {
            $this->stop($run, ImportRefused::NOT_CONNECTED, '');

            return null;
        }
        try {
            if (!self::downloading($run)) {
                $wait = $this->export($run, $client);
                if (self::READY !== $wait) {
                    $this->store->save($run);

                    return $wait;
                }
            }

            return $this->download($run, $client, $deadline);
        } catch (CloudFailure $failure) {
            if (CloudFailure::UNAVAILABLE === $failure->kind) {
                $this->store->save($run);
                throw new RetryLater(1000 * (int) $failure->retryAfter, $failure);
            }
            $this->stop($run, $failure->refusalCode(), $failure->cloudMessage);

            return null;
        }
    }

    /**
     * Starts or follows the cloud's export; returns a delay while the cloud makes it, null when the run stopped, and
     * READY once it is done: the run then knows the package's size and SHA-256 and moves to the download.
     *
     * @throws CloudFailure
     */
    private function export(ImportRun $run, CloudClient $client): ?int
    {
        $fetch = (array) $run->fetch;
        $base = '/client/' . rawurlencode($client->connection()->cid) . '/migration/exports';
        $answer = is_string($fetch['exportId'] ?? null)
            ? $client->dashboard('GET', $base . '/' . rawurlencode($fetch['exportId']))
            : $client->dashboard('POST', $base, []);
        $export = is_array($answer->body['export'] ?? null) ? $answer->body['export'] : [];
        if (!is_string($export['id'] ?? null) || '' === $export['id']) {
            $this->fail($run, 'unexpected_answer', 'The cloud answered no export.');

            return null;
        }
        $fetch['exportId'] = $export['id'];
        $run->fetch = $fetch;
        $status = (string) ($export['status'] ?? '');
        if (in_array($status, self::ENDED, true)) {
            $problem = is_array($export['problem'] ?? null) ? $export['problem'] : [];
            $code = is_string($problem['code'] ?? null) ? $problem['code'] : 'export_' . $status;
            $this->fail($run, $code, is_string($problem['message'] ?? null) ? $problem['message'] : '');

            return null;
        }
        if ('done' !== $status) {
            return $this->followDelay;
        }
        $size = $export['size'] ?? null;
        $sha256 = $export['sha256'] ?? null;
        if (!is_int($size) || $size < 1 || !is_string($sha256) || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            $this->fail($run, 'unexpected_answer', 'The cloud\'s export has no package size or SHA-256.');

            return null;
        }
        if ($size > CloudImport::MAX_SIZE) {
            $this->fail($run, ImportRefused::TOO_LARGE, ImportMessages::text(ImportRefused::TOO_LARGE));

            return null;
        }
        $fetch['phase'] = 'download';
        $fetch['sha256'] = $sha256;
        $run->fetch = $fetch;
        $run->size = $size;
        $run->received = 0;
        $run->file = self::fileName($client->connection()->cid, $this->clock->milliseconds());

        return self::READY;
    }

    /**
     * Downloads the next slices; at the end, verifies the file and checks it.
     *
     * @throws CloudFailure
     * @throws RetryLater A truncated answer: the slice is fetched again later.
     * @throws ExportFailure
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    private function download(ImportRun $run, CloudClient $client, Deadline $deadline): ?int
    {
        $fetch = (array) $run->fetch;
        $path = '/client/' . rawurlencode($client->connection()->cid) . '/migration/exports/'
            . rawurlencode((string) $fetch['exportId']) . '/package';
        for ($sent = 0; $run->received < $run->size; ++$sent) {
            if ($sent >= self::SLICES || ($sent > 0 && $deadline->passed())) {
                $this->store->save($run);

                return 0;
            }
            $from = $run->received;
            $to = min($run->size, $from + $this->slice) - 1;
            $response = $client->download($path, $from, $to, self::SLICE_TIMEOUT, '"' . $fetch['sha256'] . '"');
            $etag = trim((string) $response->header('ETag'), " \"W/");
            if ('' !== $etag && $etag !== $fetch['sha256']) {
                $this->stop($run, 'package_changed', 'The cloud serves another package than its export.');

                return null;
            }
            $bytes = $response->body;
            if (200 === $response->status && 0 === $from && strlen($bytes) === $run->size) {
                // A server that ignores Range sends the whole package; it is taken when it fits one answer.
                $to = $run->size - 1;
            } elseif (206 !== $response->status || !self::rangeIs($response->header('Content-Range'), $from, $to)) {
                $this->stop($run, 'unexpected_answer', 'The cloud did not answer the range asked for.');

                return null;
            }
            if (strlen($bytes) !== $to - $from + 1) {
                $this->store->save($run);
                throw new RetryLater(0, ExportFailure::because('The cloud\'s answer was cut short.'));
            }
            $run->received = $this->storage->append($run->directory, ImportSteps::PACKAGE, $from, $bytes);
            $this->store->save($run);
        }
        $actual = hash_file('sha256', $this->storage->path($run->directory, ImportSteps::PACKAGE));
        if (false === $actual || !hash_equals((string) $fetch['sha256'], $actual)) {
            $this->storage->remove($run->directory);
            $run->status = ImportRun::REFUSED;
            $run->problem = ['code' => 'checksum', 'message' => 'The downloaded package is not the one Quelora Cloud'
                . ' made (its SHA-256 differs). Bring the data back again.'];
            $run->finishedAt = $this->clock->milliseconds();
            $this->store->save($run);

            return null;
        }
        $fetch['phase'] = 'done';
        $run->fetch = $fetch;
        $run->status = ImportRun::UPLOADING;
        $this->store->save($run);
        ($this->check)();

        return null;
    }

    /**
     * Whether the run downloads the package (the cloud's export is done).
     */
    private static function downloading(ImportRun $run): bool
    {
        return 'download' === ($run->fetch['phase'] ?? null);
    }

    /**
     * Whether a `Content-Range` header names exactly the bytes asked for.
     */
    private static function rangeIs(?string $header, int $from, int $to): bool
    {
        return null !== $header && 1 === preg_match('/^bytes\s+(\d+)-(\d+)\/(\d+|\*)$/', trim($header), $match)
            && (int) $match[1] === $from && (int) $match[2] === $to;
    }

    /**
     * Records why the download stopped.
     */
    private function fail(ImportRun $run, string $code, string $message): void
    {
        $fetch = (array) $run->fetch;
        $fetch['problem'] = ['code' => mb_substr($code, 0, 60), 'message' => mb_substr($message, 0, 500)];
        $run->fetch = $fetch;
    }

    /**
     * Records why the download stopped and saves the run.
     */
    private function stop(ImportRun $run, string $code, string $message): void
    {
        $this->fail($run, $code, $message);
        $this->store->save($run);
    }

    /**
     * The downloaded package's name as shown.
     */
    private static function fileName(string $cid, int $milliseconds): string
    {
        return 'quelora-cloud-' . strtolower((string) preg_replace('/[^A-Za-z0-9-]+/', '', $cid)) . '-'
            . gmdate('Ymd-His', intdiv($milliseconds, 1000)) . '.zip';
    }
}
