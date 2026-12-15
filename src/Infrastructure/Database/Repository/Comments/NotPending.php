<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use RuntimeException;

/**
 * A moderator tried to approve a comment that was not waiting for approval, but hidden by a moderator
 * (specs/frontend-moderation.md §4). Nothing was changed.
 */
final class NotPending extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The comment is not pending approval.');
    }
}
