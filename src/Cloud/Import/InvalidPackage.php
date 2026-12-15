<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use RuntimeException;

/**
 * A package the import refuses (specs/migration-format.md "Import", step 1): not a ZIP it reads, a manifest of
 * another format, version or direction, a file whose checksum or count differs from the manifest, another site's
 * `cid`. Nothing is imported from it.
 */
final class InvalidPackage extends RuntimeException
{
    /**
     * @param string $reason  A code: `not_zip`, `damaged`, `missing_file`, `invalid_manifest`, `format`,
     *                        `schema_version`, `direction`, `checksum`, `count`, `cid_mismatch`, `unreadable`,
     *                        `unwritable`.
     * @param string $message What is wrong, in English, for the administrator.
     */
    public function __construct(public string $reason, string $message)
    {
        parent::__construct($message);
    }
}
