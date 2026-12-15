<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\HookGuard;
use WP_Post;

/**
 * Callbacks that follow WordPress posts (Plugin registers them): creation on publish and content refresh after a
 * save (decision D73), and the trash lifecycle of decision D9.
 */
final class PostHooks
{
    /**
     * @param PostSync  $sync  The reactions.
     * @param HookGuard $guard Keeps storage errors from breaking the WordPress action.
     */
    public function __construct(private PostSync $sync, private HookGuard $guard)
    {
    }

    /**
     * `wp_after_insert_post`: fired once a post, its terms and its meta are saved. `save_post` fires before the
     * block editor stores the terms, so the tags and categories read there could be the previous ones.
     *
     * @param int|string $postId Id of the saved post.
     * @param mixed      $post   The saved post (WP_Post).
     */
    public function onSaved(int|string $postId, mixed $post): void
    {
        if (!$post instanceof WP_Post || $this->guard->otherSite()) {
            return;
        }
        $this->guard->run('wp_after_insert_post', fn () => $this->sync->saved($post));
    }

    /**
     * `trashed_post`: fired after a post moved to the trash.
     *
     * @param int|string $postId Id of the trashed post.
     */
    public function onTrashed(int|string $postId): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $this->guard->run('trashed_post', fn () => $this->sync->trashed((int) $postId, self::currentUserId()));
    }

    /**
     * `untrashed_post`: fired after a post left the trash.
     *
     * @param int|string $postId Id of the restored post.
     */
    public function onUntrashed(int|string $postId): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $this->guard->run('untrashed_post', fn () => $this->sync->untrashed((int) $postId));
    }

    /**
     * `deleted_post`: fired after a post was deleted permanently.
     *
     * @param int|string $postId Id of the deleted post.
     */
    public function onDeleted(int|string $postId): void
    {
        if ($this->guard->otherSite()) {
            return;
        }
        $this->guard->run('deleted_post', fn () => $this->sync->deleted((int) $postId, self::currentUserId()));
    }

    /**
     * The user acting, or null outside a logged-in request (WP-Cron emptying the trash, WP-CLI).
     */
    private static function currentUserId(): ?int
    {
        $userId = get_current_user_id();

        return $userId > 0 ? $userId : null;
    }
}
