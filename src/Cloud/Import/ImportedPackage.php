<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reading the import's own extracted files line by line.

/**
 * A checked package as an extension's import sees it (PackageImporter::importStep()): the manifest's counts, the
 * extracted collection files read line by line, the extracted files of a folder, the package's time and `cid`, and the
 * import's report, where the extension counts what it read and skipped as the core does.
 */
final class ImportedPackage
{
    /** Notes kept in the report. */
    private const NOTES = 100;

    /** @var Closure(): void */
    private Closure $turnOn;

    /**
     * @param ExportStorage   $storage The import's files.
     * @param ImportRun       $run     The import (its manifest, folder and report).
     * @param Closure(): void $turnOn  Turns the extension on (ExtensionRegistry::enable()).
     */
    public function __construct(private ExportStorage $storage, private ImportRun $run, Closure $turnOn)
    {
        $this->turnOn = $turnOn;
    }

    /**
     * When the package was made, in milliseconds since the epoch.
     */
    public function createdAt(): int
    {
        return (int) $this->run->manifest?->createdAt;
    }

    /**
     * The tenant id the package names.
     */
    public function cid(): string
    {
        return (string) $this->run->manifest?->cid;
    }

    /**
     * The documents (or files) of a collection or folder the package lists, or null when it lists none.
     */
    public function count(string $collection): ?int
    {
        $manifest = $this->run->manifest;

        return $manifest?->collections[$collection]['count'] ?? $manifest?->directories[$collection]['count'] ?? null;
    }

    /**
     * Up to `$max` lines of a collection's file from a byte offset: the lines, the offset after each, the offset to
     * continue from and whether the file ends there.
     *
     * @return array{lines: list<string>, ends: list<int>, next: int, eof: bool}
     * @throws ExportFailure When the file cannot be read.
     */
    public function lines(string $collection, int $offset, int $max): array
    {
        if (null === ($this->run->manifest?->collections[$collection] ?? null)) {
            return ['lines' => [], 'ends' => [], 'next' => $offset, 'eof' => true];
        }

        return self::read($this->storage->path($this->run->directory, $collection . '.jsonl'), $offset, $max);
    }

    /**
     * The extracted files of a folder, in the order of their names: each file's name in the package and where it is
     * now (removed with the import's other files at its end).
     *
     * @return list<array{name: string, path: string}>
     * @throws ExportFailure
     */
    public function files(string $collection): array
    {
        if (null === ($this->run->manifest?->directories[$collection] ?? null)) {
            return [];
        }
        $files = [];
        foreach (ImportSteps::folderList($this->storage, $this->run->directory, $collection) as $index => $entry) {
            $files[] = [
                'name' => $entry[1],
                'path' => $this->storage->path($this->run->directory, ImportSteps::folderFile($collection, $index)),
            ];
        }

        return $files;
    }

    /**
     * Adds to a collection's line of the report (documents read, imported and skipped).
     */
    public function tally(string $collection, int $read, int $imported, int $skipped): void
    {
        $stats = $this->run->report['collections'][$collection] ?? ['read' => 0, 'imported' => 0, 'skipped' => 0];
        $stats['read'] += $read;
        $stats['imported'] += $imported;
        $stats['skipped'] += $skipped;
        $this->run->report['collections'][$collection] = $stats;
    }

    /**
     * Records a skipped document in the report (the first ones by name, all of them by count in tally()).
     *
     * @param int $line The document's line in its file, from 1.
     */
    public function skip(string $collection, int $line, ?string $id, string $reason): void
    {
        $skipped = $this->run->report['skipped'] ?? [];
        if (count($skipped) < ImportSteps::SAMPLE) {
            $skipped[] = ['collection' => $collection, 'line' => $line, 'id' => $id, 'reason' => $reason];
        }
        $this->run->report['skipped'] = $skipped;
    }

    /**
     * Adds a line (English, shown as it is) to the report's notes: what the administrator should know.
     */
    public function note(string $text): void
    {
        $notes = $this->run->report['notes'] ?? [];
        if (count($notes) < self::NOTES) {
            $notes[] = $text;
        }
        $this->run->report['notes'] = $notes;
    }

    /**
     * Turns the extension on (its defaults are written only where nothing is stored, so the imported data stays).
     */
    public function turnOn(): void
    {
        ($this->turnOn)();
    }

    /**
     * Up to `$max` lines of a file from a byte offset (empty lines skipped).
     *
     * @return array{lines: list<string>, ends: list<int>, next: int, eof: bool}
     * @throws ExportFailure When the file cannot be read.
     */
    public static function read(string $path, int $offset, int $max): array
    {
        $handle = @fopen($path, 'rb');
        if (false === $handle) {
            throw ExportFailure::because('A package file cannot be read.');
        }
        $lines = [];
        $ends = [];
        try {
            fseek($handle, $offset);
            while (count($lines) < $max) {
                $line = fgets($handle);
                if (false === $line) {
                    break;
                }
                $trimmed = rtrim($line, "\r\n");
                $position = (int) ftell($handle);
                if ('' !== $trimmed) {
                    $lines[] = $trimmed;
                    $ends[] = $position;
                }
            }
            $next = (int) ftell($handle);
            $size = (int) fstat($handle)['size'];
        } finally {
            fclose($handle);
        }

        return ['lines' => $lines, 'ends' => $ends, 'next' => $next, 'eof' => $next >= $size];
    }
}
