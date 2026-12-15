<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use WP_Post;

/**
 * Whether readers and members may see and act on a Quelora post: it is active (decision D9) and, when it is linked to
 * a WordPress post, that post is published and has no password. A draft, a scheduled, a pending or a private post
 * keeps its Quelora post (the editor saves its settings before publishing) but stays out of the public API, whose
 * entities are derived from post ids and therefore guessable. An unlinked post (imported, or whose WordPress post was
 * deleted) is judged by its own status only.
 */
final class PostVisibility
{
    /** The WordPress status of a public post. */
    private const PUBLISHED = 'publish';

    public static function isPublic(PostRecord $post): bool
    {
        if (PostRecord::STATUS_ACTIVE !== $post->deletionStatus) {
            return false;
        }
        if (null === $post->wpPostId) {
            return true;
        }
        $wpPost = get_post($post->wpPostId);

        return $wpPost instanceof WP_Post && self::PUBLISHED === $wpPost->post_status && '' === $wpPost->post_password;
    }

    /**
     * Loads the linked WordPress posts of many Quelora posts in one query, before isPublic() reads them one by one.
     *
     * @param iterable<PostRecord> $posts
     */
    public static function prime(iterable $posts): void
    {
        $ids = [];
        foreach ($posts as $post) {
            if (null !== $post->wpPostId) {
                $ids[] = $post->wpPostId;
            }
        }
        if ([] !== $ids) {
            _prime_post_caches(array_values(array_unique($ids)), false, false);
        }
    }
}
