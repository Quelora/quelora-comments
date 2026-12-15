<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

/**
 * How far the import of native comments is: of the importable comments on the posts that take Quelora comments
 * (published posts of the enabled types), how many were imported and how many skipped (no text left).
 *
 * @immutable
 */
final class ImportProgress
{
    /**
     * @param int $importable Approved comments (not pingbacks or trackbacks) on published posts of enabled types.
     * @param int $imported   Those imported.
     * @param int $skipped    Those skipped because no text was left once HTML was removed.
     */
    public function __construct(public int $importable, public int $imported, public int $skipped)
    {
    }

    /**
     * Comments not handled yet.
     */
    public function remaining(): int
    {
        return max(0, $this->importable - $this->imported - $this->skipped);
    }
}
