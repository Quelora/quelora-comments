<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

use Quelora\Comments\Cloud\Import\ImportedPackage;

/**
 * An extension that brings its own collections back from a migration package of Quelora Cloud (stage 5.8,
 * specs/migration-format.md "Import"; gamification: task 7.9, specs/gamification.md §10.3), implemented by the
 * Extension class itself: the import asks every known extension, on or off, since a package may bring the data of an
 * extension the site never turned on. The export side is ExtensionHooks::exportSources().
 *
 * The core checks the collections an extension names as it checks its own (count and SHA-256 of each file; for a
 * folder, the count and the digest of its files' digests) before anything is written, runs the extension's
 * migrations before its first step (its tables exist then, while its switch is left as it was), and calls
 * importStep() after the core's collections until it reports that it is done. A collection the package does not
 * list is not given; one no known extension names is shown as not imported.
 */
interface PackageImporter
{
    /** A collection of documents (`<name>.jsonl`). */
    public const FILE = 'file';

    /** A folder of files (`dir` in the manifest). */
    public const DIRECTORY = 'dir';

    /**
     * The package's collections the extension imports, by name, each FILE or DIRECTORY, in the order it reads them.
     *
     * @return array<string, string>
     */
    public function packageCollections(): array;

    /**
     * One step of the extension's import: bounded work (a batch of documents, a few files), safe to run again after
     * a failure part-way. Returns the state the next step continues from, or null once the extension's import is
     * done.
     *
     * @param ImportedPackage      $package The checked package: its files, its time and the import's report.
     * @param array<string, mixed> $state   What the previous step returned; `[]` for the first step.
     * @return array<string, mixed>|null
     */
    public function importStep(ImportedPackage $package, array $state): ?array;
}
