<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

/**
 * Where the Quelora comment counts of WordPress posts come from: the site's own `quelora_posts` table in local mode,
 * the snapshots of the cloud's threads in cloud mode (task 3.15).
 */
interface CommentCountSource
{
    /**
     * The counts of many posts, read at once.
     *
     * @param list<int> $postIds WordPress post ids, each positive and listed once.
     * @return array<int, CommentCount> By post id. A post the source knows nothing about is absent; the caller then
     *                                  keeps WordPress's own value.
     */
    public function counts(array $postIds): array;
}
