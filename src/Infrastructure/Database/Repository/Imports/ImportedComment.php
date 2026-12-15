<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Imports;

/**
 * One row of `quelora_comment_imports`: a native WordPress comment the importer handled.
 *
 * @immutable
 */
final class ImportedComment
{
    /**
     * @param int         $sourceId  `wp_comments.comment_ID`.
     * @param string|null $commentId The Quelora comment it became; null when it was skipped (no text left).
     */
    public function __construct(public int $sourceId, public ?string $commentId)
    {
    }
}
