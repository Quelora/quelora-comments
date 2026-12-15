<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use WP_Post;

/**
 * A Quelora post and the WordPress post it belongs to, if that still exists (an imported post may have no local
 * match, and a permanently deleted post leaves its Quelora post in the trash, decision D9).
 *
 * @immutable
 */
final class ResolvedPost
{
    /**
     * @param PostRecord   $post   The stored Quelora post, whatever its deletion status.
     * @param WP_Post|null $wpPost Its WordPress post.
     */
    public function __construct(public PostRecord $post, public ?WP_Post $wpPost)
    {
    }
}
