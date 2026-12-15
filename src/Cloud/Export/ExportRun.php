<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * The state of one export (specs/migration-format.md "Export"), kept between its jobs in the option
 * `quelora_comments_export` (ExportRunStore): what was written so far, so each job continues where the last one
 * stopped, and a job retried after a failure part-way writes the same bytes again.
 *
 * Steps, in order: `collections` (one batch per job, collection after collection), `client` (client.json),
 * `manifest` (manifest.json, last, once every checksum is known), `archive` (one file appended to the ZIP per job,
 * ZipWriter; the central directory after the last),
 * `cleanup` (the working files removed), then `done`.
 *
 * @phpstan-import-type ZipEntry from ZipWriter
 */
final class ExportRun
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    public const STEP_COLLECTIONS = 'collections';

    public const STEP_CLIENT = 'client';

    public const STEP_MANIFEST = 'manifest';

    public const STEP_ARCHIVE = 'archive';

    public const STEP_CLEANUP = 'cleanup';

    public const STEP_DONE = 'done';

    /**
     * @param string                                   $id          The run's id (24 hex).
     * @param string                                   $status      RUNNING, DONE or CANCELLED.
     * @param string                                   $step        The next step.
     * @param int                                      $startedAt   Epoch milliseconds.
     * @param int|null                                 $finishedAt  Epoch milliseconds, once done.
     * @param string                                   $directory   The run's folder name in the export storage.
     * @param string                                   $file        The package's file name.
     * @param list<ExportCollection>                   $collections The collections, in package order.
     * @param int                                      $index       The collection being written (collections),
     *                                                              or the files already archived (archive).
     * @param string|null                              $clientSha256 The digest of client.json, once written.
     * @param list<string>                             $warnings    The manifest's warnings.
     * @param array{size: int, sha256: string}|null    $package     The finished ZIP.
     * @param int                                      $stepsDone   Steps done, for the progress.
     * @param list<ZipEntry>                           $entries     The ZIP's entries written so far.
     * @param int                                      $archiveBytes Where the ZIP's next entry starts.
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $step,
        public int $startedAt,
        public ?int $finishedAt,
        public string $directory,
        public string $file,
        public array $collections,
        public int $index = 0,
        public ?string $clientSha256 = null,
        public array $warnings = [],
        public ?array $package = null,
        public int $stepsDone = 0,
        public array $entries = [],
        public int $archiveBytes = 0
    ) {
    }

    /**
     * The steps of the whole run, for the progress: one per batch of each collection (at least one; a folder's
     * batches are ExportSteps::FILES_BATCH files), client.json, the manifest, one per archived file (each file of a
     * folder), the cleanup.
     */
    public function stepsTotal(int $batchSize): int
    {
        $total = 0;
        $archived = 2;
        foreach ($this->collections as $collection) {
            $size = max($collection->expected, $collection->count);
            $batch = null === $collection->dir ? $batchSize : ExportSteps::FILES_BATCH;
            $total += max(1, (int) ceil($size / max(1, $batch)));
            $archived += null === $collection->dir ? 1 : $size;
        }

        return $total + 2 + $archived + 1;
    }

    /**
     * The run's working files, in the order they are written: the collections (a folder's list of files), client.json,
     * then manifest.json. The archive takes them in this order, a folder's files in the place of its list.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = array_map(static fn (ExportCollection $collection): string => $collection->file(), $this->collections);
        $files[] = Manifest::CLIENT_FILE;
        $files[] = Manifest::FILE;

        return $files;
    }

    /**
     * The stored form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'step' => $this->step,
            'startedAt' => $this->startedAt,
            'finishedAt' => $this->finishedAt,
            'directory' => $this->directory,
            'file' => $this->file,
            'collections' => array_map(
                static fn (ExportCollection $collection): array => $collection->toArray(),
                $this->collections
            ),
            'index' => $this->index,
            'clientSha256' => $this->clientSha256,
            'warnings' => $this->warnings,
            'package' => $this->package,
            'stepsDone' => $this->stepsDone,
            'entries' => $this->entries,
            'archiveBytes' => $this->archiveBytes,
        ];
    }

    /**
     * A run from its stored form; null when the value is not one (a damaged option counts as no export).
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $id = $value['id'] ?? null;
        $status = $value['status'] ?? null;
        $step = $value['step'] ?? null;
        $directory = $value['directory'] ?? null;
        $file = $value['file'] ?? null;
        $collections = $value['collections'] ?? null;
        if (
            !is_string($id) || !in_array($status, [self::RUNNING, self::DONE, self::CANCELLED], true)
            || !is_string($step) || !is_string($directory) || !is_string($file) || !is_array($collections)
            || !is_int($value['startedAt'] ?? null)
        ) {
            return null;
        }
        $parsed = [];
        foreach ($collections as $collection) {
            $item = ExportCollection::fromArray($collection);
            if (null === $item) {
                return null;
            }
            $parsed[] = $item;
        }
        $package = $value['package'] ?? null;
        $package = is_array($package) && is_int($package['size'] ?? null) && is_string($package['sha256'] ?? null)
            ? ['size' => $package['size'], 'sha256' => $package['sha256']]
            : null;
        $entries = [];
        foreach (is_array($value['entries'] ?? null) ? $value['entries'] : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null)) {
                return null;
            }
            foreach (['crc', 'compressed', 'size', 'offset', 'method', 'end'] as $key) {
                if (!is_int($entry[$key] ?? null)) {
                    return null;
                }
            }
            $entries[] = [
                'name' => $entry['name'],
                'crc' => $entry['crc'],
                'compressed' => $entry['compressed'],
                'size' => $entry['size'],
                'offset' => $entry['offset'],
                'method' => $entry['method'],
                'end' => $entry['end'],
            ];
        }
        $finished = $value['finishedAt'] ?? null;
        $client = $value['clientSha256'] ?? null;
        $warnings = $value['warnings'] ?? [];

        return new self(
            $id,
            $status,
            $step,
            $value['startedAt'],
            is_int($finished) ? $finished : null,
            $directory,
            $file,
            $parsed,
            is_int($value['index'] ?? null) ? $value['index'] : 0,
            is_string($client) ? $client : null,
            is_array($warnings) ? array_values(array_filter($warnings, 'is_string')) : [],
            $package,
            is_int($value['stepsDone'] ?? null) ? $value['stepsDone'] : 0,
            $entries,
            is_int($value['archiveBytes'] ?? null) ? $value['archiveBytes'] : 0
        );
    }
}
