<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use JsonException;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * Does one step of an export (ExportRun): one batch of a collection, client.json, the manifest, one file into the
 * ZIP, or the cleanup. Each export job runs one step, so a job stays far below the queue runner's budget and a site
 * with a short PHP time limit still finishes; a step that fails part-way is safe to run again (files are cut back to
 * the last finished batch, the ZIP replaces an entry of the same name).
 */
final class ExportSteps
{
    /** Documents per batch (specs/migration-format.md "Export", step 1). */
    public const BATCH = 1000;

    /** Files of a folder (ExportFiles) listed and hashed per batch: images of up to a few megabytes each. */
    public const FILES_BATCH = 100;

    /** @var Closure(): list<ExportSource|ExportFiles> */
    private Closure $sources;

    /** @var Closure(): array{url: string, cid: string, locale: string, timezone: string} */
    private Closure $site;

    /**
     * @param ExportStorage                                   $storage The export's files.
     * @param Closure(): list<ExportSource|ExportFiles>       $sources The package's collections and folders, core and
     *                                                                 extensions.
     * @param ClientDocument                                  $client  client.json.
     * @param ZipWriter                                       $zip     The ZIP.
     * @param Closure(): array{url: string, cid: string, locale: string, timezone: string} $site The manifest's site.
     * @param string                                          $version The plugin version.
     * @param Clock                                           $clock   The manifest's and the run's times.
     * @param int                                             $batch   Documents per batch.
     */
    public function __construct(
        private ExportStorage $storage,
        Closure $sources,
        private ClientDocument $client,
        private ZipWriter $zip,
        Closure $site,
        private string $version,
        private Clock $clock,
        private int $batch = self::BATCH
    ) {
        $this->sources = $sources;
        $this->site = $site;
    }

    /**
     * Documents per batch.
     */
    public function batchSize(): int
    {
        return max(1, $this->batch);
    }

    /**
     * Does the run's next step and records it in the run.
     *
     * @throws ExportFailure When a file cannot be written, a collection is gone or the ZIP cannot be built.
     * @throws DatabaseError When a table cannot be read.
     * @throws JsonException When a value cannot be encoded (text that is not UTF-8).
     */
    public function step(ExportRun $run): void
    {
        switch ($run->step) {
            case ExportRun::STEP_COLLECTIONS:
                $this->collectionBatch($run);
                break;
            case ExportRun::STEP_CLIENT:
                $this->clientFile($run);
                break;
            case ExportRun::STEP_MANIFEST:
                $this->manifestFile($run);
                break;
            case ExportRun::STEP_ARCHIVE:
                $this->archiveFile($run);
                break;
            case ExportRun::STEP_CLEANUP:
                $this->cleanup($run);
                break;
            default:
                return;
        }
        ++$run->stepsDone;
    }

    /**
     * Writes the next batch of the current collection.
     *
     * @throws ExportFailure
     * @throws DatabaseError
     * @throws JsonException
     */
    private function collectionBatch(ExportRun $run): void
    {
        $collection = $run->collections[$run->index] ?? null;
        if (null === $collection) {
            $run->step = ExportRun::STEP_CLIENT;
            $run->index = 0;
            return;
        }
        $source = $this->source($collection->name);
        if ($source instanceof ExportFiles) {
            $this->filesBatch($run, $collection, $source);
            return;
        }
        $batch = $source->batch($collection->cursor, $this->batchSize());
        $lines = '';
        foreach ($batch->documents as $document) {
            $lines .= ExtendedJson::line($document);
        }
        $collection->bytes = $this->storage->append($run->directory, $collection->file(), $collection->bytes, $lines);
        $collection->count += count($batch->documents);
        $collection->cursor = $batch->last;
        if ($batch->more) {
            return;
        }
        $collection->sha256 = $this->storage->sha256($run->directory, $collection->file());
        $this->nextCollection($run);
    }

    /**
     * Lists and hashes the next batch of a folder's files into its working list; once all are listed, the folder's
     * digest is that of their digests (FileDigests).
     *
     * @throws ExportFailure
     * @throws DatabaseError
     */
    private function filesBatch(ExportRun $run, ExportCollection $collection, ExportFiles $source): void
    {
        $names = $source->names($collection->cursor, self::FILES_BATCH);
        $lines = '';
        $listed = 0;
        foreach ($names as $name) {
            $path = 1 === preg_match(FileDigests::NAME, $name) ? $source->path($name) : null;
            $digest = null === $path ? false : hash_file('sha256', $path);
            // A file removed since it was named is left out; a name the format cannot carry too.
            if (false !== $digest) {
                $lines .= $digest . ' ' . $name . "\n";
                ++$listed;
            }
        }
        $collection->bytes = $this->storage->append($run->directory, $collection->file(), $collection->bytes, $lines);
        $collection->count += $listed;
        if ([] !== $names) {
            $collection->cursor = $names[count($names) - 1];
        }
        if (count($names) >= self::FILES_BATCH) {
            return;
        }
        $collection->sha256 = FileDigests::of(array_column($this->listed($run, $collection), 0));
        $this->nextCollection($run);
    }

    /**
     * The files a folder's working list names, in order: digest and name of each.
     *
     * @return list<array{0: string, 1: string}>
     * @throws ExportFailure
     */
    private function listed(ExportRun $run, ExportCollection $collection): array
    {
        $files = [];
        foreach (explode("\n", (string) $this->storage->read($run->directory, $collection->file())) as $line) {
            $parts = explode(' ', $line, 2);
            if (2 === count($parts)) {
                $files[] = [$parts[0], $parts[1]];
            }
        }

        return $files;
    }

    private function nextCollection(ExportRun $run): void
    {
        ++$run->index;
        if ($run->index >= count($run->collections)) {
            $run->step = ExportRun::STEP_CLIENT;
            $run->index = 0;
        }
    }

    /**
     * Writes client.json.
     *
     * @throws ExportFailure
     * @throws JsonException
     */
    private function clientFile(ExportRun $run): void
    {
        $client = $this->client->build();
        $this->storage->write($run->directory, ClientDocument::FILE, self::json($client['document']));
        $run->clientSha256 = $this->storage->sha256($run->directory, ClientDocument::FILE);
        $run->warnings = array_values(array_unique(array_merge($run->warnings, $client['warnings'])));
        $run->step = ExportRun::STEP_MANIFEST;
    }

    /**
     * Writes manifest.json, now that every digest is known.
     *
     * @throws ExportFailure
     * @throws JsonException
     */
    private function manifestFile(ExportRun $run): void
    {
        $manifest = Manifest::of($run, ($this->site)(), $this->version, Manifest::time($this->clock->milliseconds()));
        $this->storage->write($run->directory, Manifest::FILE, self::json($manifest));
        $run->step = ExportRun::STEP_ARCHIVE;
        $run->index = 0;
    }

    /**
     * Appends the next file to the ZIP; after the last one, writes the central directory and gives the ZIP its final
     * name.
     *
     * @throws ExportFailure
     */
    private function archiveFile(ExportRun $run): void
    {
        $files = $this->entries($run);
        $partial = $run->file . '.part';
        $time = (int) floor($run->startedAt / 1000);
        // A retry of the last step after its rename finds the ZIP already finished, and no partial file to add to.
        $finished = null === $this->storage->size($run->directory, $partial)
            && null !== $this->storage->size($run->directory, $run->file);
        $file = $finished ? null : ($files[$run->index] ?? null);
        if (null !== $file) {
            $entry = $this->zip->add(
                $this->storage->path($run->directory, $partial),
                $run->archiveBytes,
                $file[1](),
                $file[0],
                $time
            );
            $run->entries = array_slice($run->entries, 0, $run->index);
            $run->entries[] = $entry;
            $run->archiveBytes = $entry['end'];
            ++$run->index;
            if ($run->index < count($files)) {
                return;
            }
        }
        if (!$finished) {
            $path = $this->storage->path($run->directory, $partial);
            $this->zip->finish($path, $run->archiveBytes, $run->entries, $time);
            $this->storage->rename($run->directory, $partial, $run->file);
        }
        $run->package = [
            'size' => (int) $this->storage->size($run->directory, $run->file),
            'sha256' => $this->storage->sha256($run->directory, $run->file),
        ];
        $run->step = ExportRun::STEP_CLEANUP;
        $run->index = 0;
    }

    /**
     * The ZIP's entries in order, each with its name and its path (resolved when the entry is written): the
     * collections' files and each listed file of a folder (`<folder>/<name>`), client.json, then manifest.json.
     *
     * @return list<array{0: string, 1: Closure(): string}>
     * @throws ExportFailure
     */
    private function entries(ExportRun $run): array
    {
        $entries = [];
        foreach ($run->collections as $collection) {
            if (null === $collection->dir) {
                $file = $collection->file();
                $entries[] = [$file, fn (): string => $this->storage->path($run->directory, $file)];
                continue;
            }
            $dir = $collection->dir;
            $name = $collection->name;
            foreach ($this->listed($run, $collection) as [, $file]) {
                $entries[] = [$dir . $file, fn (): string => $this->filePath($name, $file)];
            }
        }
        foreach ([Manifest::CLIENT_FILE, Manifest::FILE] as $file) {
            $entries[] = [$file, fn (): string => $this->storage->path($run->directory, $file)];
        }

        return $entries;
    }

    /**
     * Where a listed file of a folder is now.
     *
     * @throws ExportFailure When it is gone: the package would not match its manifest.
     */
    private function filePath(string $collection, string $name): string
    {
        $source = $this->source($collection);
        $path = $source instanceof ExportFiles ? $source->path($name) : null;
        if (null === $path) {
            $failure = ExportFailure::because(
                "The file {$name} was removed during the export. Start the export again."
            );
            throw $failure;
        }

        return $path;
    }

    /**
     * Removes the working files (client.json holds the provider keys in plain text): only the ZIP stays.
     */
    private function cleanup(ExportRun $run): void
    {
        foreach ($run->files() as $file) {
            $this->storage->delete($run->directory, $file);
        }
        $run->step = ExportRun::STEP_DONE;
        $run->status = ExportRun::DONE;
        $run->finishedAt = $this->clock->milliseconds();
    }

    /**
     * The source of a collection or folder.
     *
     * @throws ExportFailure When no source has that name any more (an extension was turned off meanwhile).
     */
    private function source(string $name): ExportSource|ExportFiles
    {
        foreach (($this->sources)() as $source) {
            if ($source->collection() === $name) {
                return $source;
            }
        }
        $failure = ExportFailure::because("The collection {$name} is no longer available. Start the export again.");
        throw $failure;
    }

    /**
     * A JSON file of the package: pretty-printed UTF-8 with a final line break.
     *
     * @param array<string, mixed> $value
     * @throws JsonException
     */
    private static function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . "\n";
    }
}
