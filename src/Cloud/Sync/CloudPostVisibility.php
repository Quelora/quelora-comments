<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Domain\Posts\WordPressPosts;
use WP_Post;

/**
 * Which WordPress posts the cloud may serve, and which ones WordPress sent to the cloud's trash (specs/cloud-mode.md
 * §6.1, decision D111).
 *
 * A post is public when it is published without a password, the posts whose comments the local public API serves
 * (decision D78). In cloud mode a post that stops being public (unpublished, made private, scheduled again or given a
 * password) goes to the cloud's trash, and comes back when it is public again; WordPress's trash does the same.
 *
 * The post meta `_quelora_comments_cloud_hidden` marks a post that WordPress sent to the cloud's trash and has not
 * restored since: the next upsert of the post, once public again, restores it (CloudPostItems::send()). Without the
 * mark a post published for the first time would cost a restore call that the cloud answers with a 404.
 */
final class CloudPostVisibility
{
    /** The post meta of a post WordPress sent to the cloud's trash. */
    public const META = '_quelora_comments_cloud_hidden';

    /**
     * Whether the cloud may serve the post's comments: published, without a password.
     */
    public static function isPublic(WP_Post $post): bool
    {
        return WordPressPosts::PUBLISHED === $post->post_status && '' === $post->post_password;
    }

    /**
     * Marks the post as sent to the cloud's trash.
     */
    public function hide(int $postId): void
    {
        if ($postId > 0) {
            update_post_meta($postId, self::META, '1');
        }
    }

    /**
     * Whether WordPress sent the post to the cloud's trash and has not restored it since.
     */
    public function isHidden(int $postId): bool
    {
        return $postId > 0 && '' !== (string) get_post_meta($postId, self::META, true);
    }

    /**
     * Clears the mark: the post was restored in the cloud.
     */
    public function shown(int $postId): void
    {
        if ($postId > 0) {
            delete_post_meta($postId, self::META);
        }
    }
}
