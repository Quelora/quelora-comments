<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use RuntimeException;

/**
 * A moderator tried to show again a comment its author deleted (decision D77). Nothing was changed.
 */
final class DeletedByAuthor extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The comment was deleted by its author.');
    }
}
