<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * One collection of a migration package (specs/migration-format.md): its documents, read in batches in a stable
 * order, so an export resumes after the last document it wrote. The core's collections are TableSource; an extension
 * contributes its own (ExtensionHooks::exportSources(), task 7.9 for gamification).
 */
interface ExportSource
{
    /**
     * The Mongo collection name, also the file name without `.jsonl`: 1–64 of `[a-z0-9_]`, starting with a letter.
     */
    public function collection(): string;

    /**
     * How many documents the collection has now (for the progress; the package counts what it wrote).
     *
     * @throws DatabaseError
     */
    public function count(): int;

    /**
     * Up to `$limit` documents after the cursor `$after` (`''` for the first batch), in cursor order.
     *
     * @throws DatabaseError
     */
    public function batch(string $after, int $limit): ExportBatch;
}
