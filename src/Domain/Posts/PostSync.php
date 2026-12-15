<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Id\EntityId;
use WP_Post;

/**
 * Keeps Quelora posts in step with WordPress posts: creation when a post of an enabled type is published (decision
 * D73, as the original's sync did), content on later saves, and the trash lifecycle of decision D9 (trashed → trash,
 * restored → active, permanently deleted → stays in the trash).
 */
final class PostSync
{
    /**
     * @param PostRepository  $posts       Quelora posts.
     * @param PostProvisioner $provisioner Copies the content.
     */
    public function __construct(private PostRepository $posts, private PostProvisioner $provisioner)
    {
    }

    /**
     * A WordPress post was saved: a published post of an enabled type gets its Quelora post, and an existing one
     * takes the new title, link, description, image and terms. Other statuses are ignored, as by the original sync
     * (a draft's permalink is not its public URL).
     *
     * @throws DatabaseError
     */
    public function saved(WP_Post $wpPost): ?PostRecord
    {
        if (WordPressPosts::PUBLISHED !== $wpPost->post_status) {
            return null;
        }

        return $this->provisioner->ensureForWpPost($wpPost);
    }

    /**
     * A WordPress post went to the trash: its active Quelora post follows (the original only trashes active posts).
     *
     * @param int|null $byUserId The WordPress user who trashed it, when known.
     * @throws DatabaseError
     */
    public function trashed(int $wpPostId, ?int $byUserId): ?PostRecord
    {
        $post = $this->stored($wpPostId);

        return null === $post ? null : $this->trash($post, $byUserId);
    }

    /**
     * The rule of trashed() for a Quelora post already read: an active post goes to the trash, any other stays as it
     * is. The reconcile after cloud mode (PostReconciler, decision D157) applies it to the rows it walks.
     *
     * @param int|null $byUserId The WordPress user who trashed it, when known.
     * @throws DatabaseError
     */
    public function trash(PostRecord $post, ?int $byUserId): ?PostRecord
    {
        if (PostRecord::STATUS_ACTIVE !== $post->deletionStatus) {
            return $post;
        }

        return $this->posts->moveToTrash($post->id, $byUserId);
    }

    /**
     * A WordPress post left the trash: its trashed Quelora post is active again, and its comments show again.
     *
     * @throws DatabaseError
     */
    public function untrashed(int $wpPostId): ?PostRecord
    {
        $post = $this->stored($wpPostId);
        if (null === $post || PostRecord::STATUS_TRASH !== $post->deletionStatus) {
            return $post;
        }

        return $this->posts->restoreFromTrash($post->id);
    }

    /**
     * A WordPress post was deleted permanently: its Quelora post stays in the trash (moved there first when the post
     * skipped the trash) and loses the link to a post that no longer exists.
     *
     * @param int|null $byUserId The WordPress user who deleted it, when known.
     * @throws DatabaseError
     */
    public function deleted(int $wpPostId, ?int $byUserId): ?PostRecord
    {
        $post = $this->stored($wpPostId);

        return null === $post ? null : $this->delete($post, $byUserId);
    }

    /**
     * The rule of deleted() for a Quelora post already read: trash() first, then the link to the WordPress post goes.
     * The reconcile after cloud mode (PostReconciler, decision D157) applies it to the rows it walks.
     *
     * @param int|null $byUserId The WordPress user who deleted it, when known.
     * @throws DatabaseError
     */
    public function delete(PostRecord $post, ?int $byUserId): ?PostRecord
    {
        $post = $this->trash($post, $byUserId);

        return null === $post ? null : $this->posts->unlinkWpPost($post->id);
    }

    /**
     * The Quelora post of a WordPress post id, found by its entity (the canonical key; `wp_post_id` may be empty for
     * an imported post).
     *
     * @throws DatabaseError
     */
    private function stored(int $wpPostId): ?PostRecord
    {
        return $wpPostId > 0 ? $this->posts->findByEntity(EntityId::fromPostId($wpPostId)) : null;
    }
}
