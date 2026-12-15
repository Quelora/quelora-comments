<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

/**
 * The Quelora comment count of a WordPress post (task 3.15): what the posts list's "Comments" column and themes show.
 *
 * @immutable
 */
final class CommentCount
{
    /**
     * @param int         $count  The post's `commentCount` (specs/data-model.md §3.3), 0 for a post Quelora never
     *                            stored.
     * @param string|null $postId The Quelora post's `_id`, which the admin app's comments view of the post takes; null
     *                            when the admin app cannot open it (no active Quelora post, or cloud mode).
     */
    public function __construct(public int $count, public ?string $postId = null)
    {
    }
}
