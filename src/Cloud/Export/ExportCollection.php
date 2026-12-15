<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * How far one collection of an export is: the documents and bytes written to its `.jsonl` file, the cursor to
 * continue after, and its digest once complete. A folder of files (ExportFiles, `dir` set) writes instead the list of
 * its files with their digests (`<name>.files`, one `<sha256> <file name>` line per file), which the archive step
 * reads to add each file; its `count` is the files listed.
 */
final class ExportCollection
{
    /**
     * @param string      $name     The collection (ExportSource::collection()).
     * @param int         $expected The documents it had when the export started (the progress).
     * @param int         $count    The documents written.
     * @param string      $cursor   The cursor after the last document written.
     * @param int         $bytes    The file's length after the last batch written: a retried batch truncates the
     *                              file back to it, so nothing is written twice.
     * @param string|null $sha256   The file's digest, once the collection is complete; for a folder, the digest of
     *                              its files' digests (FileDigests).
     * @param string|null $dir      For a folder of files, its folder in the package (`gamification/assets/`).
     */
    public function __construct(
        public string $name,
        public int $expected,
        public int $count = 0,
        public string $cursor = '',
        public int $bytes = 0,
        public ?string $sha256 = null,
        public ?string $dir = null
    ) {
    }

    /**
     * The file name in the package; for a folder, its working list of files (never archived).
     */
    public function file(): string
    {
        return $this->name . (null === $this->dir ? '.jsonl' : '.files');
    }

    /**
     * Whether every document was written.
     */
    public function complete(): bool
    {
        return null !== $this->sha256;
    }

    /**
     * The stored form.
     *
     * @return array{
     *     name: string, expected: int, count: int, cursor: string, bytes: int, sha256: string|null, dir: string|null
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'expected' => $this->expected,
            'count' => $this->count,
            'cursor' => $this->cursor,
            'bytes' => $this->bytes,
            'sha256' => $this->sha256,
            'dir' => $this->dir,
        ];
    }

    /**
     * A collection from its stored form, or null.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (
            !is_array($value) || !is_string($value['name'] ?? null) || !is_int($value['expected'] ?? null)
            || !is_int($value['count'] ?? null) || !is_string($value['cursor'] ?? null)
            || !is_int($value['bytes'] ?? null)
        ) {
            return null;
        }
        $sha = $value['sha256'] ?? null;
        $dir = $value['dir'] ?? null;

        return new self(
            $value['name'],
            $value['expected'],
            $value['count'],
            $value['cursor'],
            $value['bytes'],
            is_string($sha) ? $sha : null,
            is_string($dir) ? $dir : null
        );
    }
}
