<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

/**
 * The digest of a folder of a migration package (ExportFiles): the SHA-256 of its files' SHA-256 digests (lowercase
 * hex), sorted, each followed by a line feed. It does not depend on the files' names or their order in the ZIP, so
 * the cloud and the plugin compute it alike (specs/migration-format.md "`manifest.json`").
 */
final class FileDigests
{
    /** A file name of a folder of the package (ExportFiles::names()). */
    public const NAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D';

    /**
     * The folder's digest.
     *
     * @param list<string> $digests The files' SHA-256 digests, in any order.
     */
    public static function of(array $digests): string
    {
        $digests = array_map('strtolower', $digests);
        sort($digests, SORT_STRING);

        return hash('sha256', implode('', array_map(static fn (string $digest): string => $digest . "\n", $digests)));
    }
}
