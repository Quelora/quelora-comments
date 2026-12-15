<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * A folder of files in a migration package (specs/migration-format.md "Package layout"), the second kind of source
 * an extension can add next to its collections (ExtensionHooks::exportSources()): for example the images of
 * gamification, `gamification/assets/<file>` (specs/gamification.md §10.2). The manifest lists it under
 * `collections` as `{"dir": "<folder>/", "count", "sha256"}`, whose digest is FileDigests::of() over the files'
 * digests, and each file is a ZIP entry `<folder>/<name>`.
 *
 * Files are listed and hashed in batches by name, then archived one per step, read from where they are: a file must
 * not change under a name while the export runs (a new content takes a new name); one removed meanwhile fails the
 * export, which then starts again.
 */
interface ExportFiles
{
    /**
     * The name it is listed under in the manifest: 1–64 of `[a-z0-9_]`, starting with a letter, not a collection's.
     */
    public function collection(): string;

    /**
     * The folder of the package, relative and ending with `/` (`gamification/assets/`).
     */
    public function directory(): string;

    /**
     * How many files it has now (for the progress; the package counts what it listed).
     *
     * @throws DatabaseError
     */
    public function count(): int;

    /**
     * Up to `$limit` file names after `$after` (`''` for the first batch), in byte order. A name is 1–191 of
     * `[A-Za-z0-9._-]`, starting with a letter or digit.
     *
     * @return list<string>
     * @throws DatabaseError
     */
    public function names(string $after, int $limit): array;

    /**
     * The file's path on the server, or null when it is gone or the name is not one of its files.
     */
    public function path(string $name): ?string;
}
