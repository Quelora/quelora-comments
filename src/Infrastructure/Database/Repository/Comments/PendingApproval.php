<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use RuntimeException;

/**
 * A moderator tried to show again a comment that waits for approval (specs/frontend-moderation.md §4)
 */
final class PendingApproval extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(' approving it is
 * the action that publishes it. Nothing was changed.:The comment is pending approval.');
    }
}
