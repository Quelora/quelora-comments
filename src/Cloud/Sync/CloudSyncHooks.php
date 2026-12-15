<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Cloud\Import\ImportingUsers;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Id\AuthorId;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use WP_Post;

/**
 * The WordPress hooks of cloud mode (specs/cloud-mode.md §6.1), registered only in cloud mode (Plugin): in local mode
 * none of these callbacks exists, so no WordPress event can lead to a cloud call. Every callback only queues a job;
 * the queue makes the calls.
 *
 * - `wp_after_insert_post` (a post of an enabled type): a public post (published without a password,
 *   CloudPostVisibility) is sent with `cloud-post-upsert`, which also restores it in the cloud when WordPress had
 *   sent it to the cloud's trash; a post that stops being public (unpublished, made private, scheduled again or
 *   given a password) goes to the cloud's trash with `cloud-post-status`, as the local public API stops serving it
 *   (decisions D78, D111). The local callback before it keeps the entity map (decision D96).
 * - `trashed_post` (a public post of an enabled type): `cloud-post-status` to the cloud's trash. Restoring from
 *   WordPress's trash leaves a draft, which stays in the cloud's trash until it is published again
 *   (`wp_after_insert_post`).
 * - `before_delete_post` (a public post deleted without going through the trash): `cloud-post-status` to the
 *   cloud's trash; a post deleted from WordPress's trash is there already.
 * - `user_register` / `profile_update`: `cloud-profile-upsert`.
 * - `deleted_user` (the account is gone, not a removal from one site of a network): `cloud-profile-erase` in
 *   `anonymize` mode, in place of the local erasure (D107).
 * - a post type enabled (`update_option_` / `add_option_quelora_comments_post_types`): `cloud-backfill` of its posts.
 *   The local callback queues the entity map's backfill in every mode.
 *
 * Posts and users are coalesced per request: each is queued once, in jobs of up to 50, when the request ends
 * (`shutdown`), so a bulk edit or a save that fires the hook twice makes one call.
 */
final class CloudSyncHooks
{
    /** WordPress's trash status. */
    private const TRASH = 'trash';

    /** @var array<int, true> Post ids to send, in the order seen. */
    private array $posts = [];

    /** @var array<int, true> User ids to send, in the order seen. */
    private array $users = [];

    /**
     * @param CloudMode           $mode           The site's mode.
     * @param JobQueue            $queue          Receives the jobs.
     * @param EnabledPostTypes    $types          The post types that take comments.
     * @param WordPressUsers      $wordPressUsers Tells a deleted account from a removed membership.
     * @param HookGuard           $guard          Keeps queue errors from breaking the WordPress action.
     * @param CloudPostVisibility $visibility     Marks the posts sent to the cloud's trash.
     * @param ImportingUsers|null $importing      The accounts an import from the cloud creates for the cloud's own
     *                                            members (stage 5.8), which are not sent back to it.
     */
    public function __construct(
        private CloudMode $mode,
        private JobQueue $queue,
        private EnabledPostTypes $types,
        private WordPressUsers $wordPressUsers,
        private HookGuard $guard,
        private CloudPostVisibility $visibility,
        private ?ImportingUsers $importing = null
    ) {
    }

    /**
     * Whether the site is in cloud mode, where these hooks replace the local ones (§6.1).
     */
    public function active(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    /**
     * Registers the callbacks (Plugin calls this in cloud mode only).
     */
    public function register(): void
    {
        // After the local callback (priority 10), which keeps the entity map.
        add_action('wp_after_insert_post', [$this, 'onSaved'], 20, 4);
        add_action('trashed_post', [$this, 'onTrashed'], 10, 2);
        add_action('before_delete_post', [$this, 'onDeleting'], 10, 2);
        add_action('user_register', [$this, 'onUserChanged']);
        add_action('profile_update', [$this, 'onUserChanged']);
        add_action('deleted_user', [$this, 'onDeletedUser']);
        add_action('update_option_' . OptionNames::POST_TYPES, [$this, 'onPostTypesUpdated'], 20, 2);
        add_action('add_option_' . OptionNames::POST_TYPES, [$this, 'onPostTypesAdded'], 20, 2);
        add_action('shutdown', [$this, 'flush']);
    }

    /**
     * `wp_after_insert_post`: a public post is sent; a post that was public and is not any more goes to the cloud's
     * trash. A post moved to WordPress's trash is left to `trashed_post`, which follows.
     *
     * @param int|string $postId Id of the saved post.
     * @param mixed      $post   The saved post (WP_Post).
     * @param mixed      $update Whether an existing post was updated.
     * @param mixed      $before The post before the update (WP_Post), null for a new post.
     */
    public function onSaved(int|string $postId, mixed $post, mixed $update = false, mixed $before = null): void
    {
        if (
            $this->guard->otherSite() || !$post instanceof WP_Post || self::TRASH === $post->post_status
            || !$this->types->isEnabled($post->post_type)
        ) {
            return;
        }
        if (CloudPostVisibility::isPublic($post)) {
            $this->posts[$post->ID] = true;
        } elseif ($before instanceof WP_Post && CloudPostVisibility::isPublic($before)) {
            $this->trash($post->ID, 'wp_after_insert_post', true);
        }
    }

    /**
     * `trashed_post`: a post that was public goes to the cloud's trash. One that was not is not in the cloud, or is
     * in its trash already (`wp_after_insert_post` sent it there when it stopped being public).
     *
     * @param int|string $postId   Id of the trashed post.
     * @param mixed      $previous Its status before the trash (WordPress 6.3 and later).
     */
    public function onTrashed(int|string $postId, mixed $previous = null): void
    {
        $postId = (int) $postId;
        $post = $postId > 0 ? get_post($postId) : null;
        if (
            $this->guard->otherSite() || !$post instanceof WP_Post || !$this->types->isEnabled($post->post_type)
            || (null !== $previous && WordPressPosts::PUBLISHED !== $previous) || '' !== $post->post_password
        ) {
            return;
        }
        $this->trash($postId, 'trashed_post', true);
    }

    /**
     * `before_delete_post`: a public post deleted at once, without going through WordPress's trash.
     *
     * @param int|string $postId Id of the post being deleted.
     * @param mixed      $post   The post (WP_Post).
     */
    public function onDeleting(int|string $postId, mixed $post = null): void
    {
        if (
            !$this->guard->otherSite() && $post instanceof WP_Post && CloudPostVisibility::isPublic($post)
            && $this->types->isEnabled($post->post_type)
        ) {
            // No mark: the post and its meta are going.
            $this->trash($post->ID, 'before_delete_post', false);
        }
    }

    /**
     * `user_register` and `profile_update`.
     *
     * @param int|string $userId Id of the user.
     */
    public function onUserChanged(int|string $userId): void
    {
        $userId = (int) $userId;
        if ($userId > 0 && !$this->guard->otherSite() && true !== $this->importing?->active()) {
            $this->users[$userId] = true;
        }
    }

    /**
     * `deleted_user`: the account is gone. On multisite the same action follows the removal of a member from one
     * site, which keeps the account and its profile.
     *
     * @param int|string $userId Id of the deleted user.
     */
    public function onDeletedUser(int|string $userId): void
    {
        $userId = (int) $userId;
        if ($userId <= 0 || $this->guard->otherSite() || $this->wordPressUsers->exists($userId)) {
            return;
        }
        unset($this->users[$userId]);
        $this->guard->run('deleted_user', fn () => $this->queue->enqueue(
            CloudProfileEraseJob::TYPE,
            CloudProfileEraseJob::payload(AuthorId::fromUserId($userId))
        ));
    }

    /**
     * `update_option_quelora_comments_post_types`.
     *
     * @param mixed $old The previous value.
     * @param mixed $new The saved value.
     */
    public function onPostTypesUpdated(mixed $old, mixed $new): void
    {
        $this->typesChanged($old, $new);
    }

    /**
     * `add_option_quelora_comments_post_types`: the first choice replaces the defaults.
     *
     * @param mixed $option The option name.
     * @param mixed $value  The saved value.
     */
    public function onPostTypesAdded(mixed $option, mixed $value): void
    {
        $this->typesChanged(null, $value);
    }

    /**
     * `shutdown`: queues the posts and users of the request, 50 a job.
     */
    public function flush(): void
    {
        $posts = array_keys($this->posts);
        $users = array_keys($this->users);
        $this->posts = [];
        $this->users = [];
        if ([] === $posts && [] === $users) {
            return;
        }
        $this->guard->run('shutdown', function () use ($posts, $users): void {
            foreach (array_chunk($posts, CloudSyncJobs::BATCH) as $chunk) {
                $this->queue->enqueue(CloudPostUpsertJob::TYPE, CloudPostUpsertJob::payload($chunk));
            }
            foreach (array_chunk($users, CloudSyncJobs::BATCH) as $chunk) {
                $this->queue->enqueue(CloudProfileUpsertJob::TYPE, CloudProfileUpsertJob::payload($chunk));
            }
        });
    }

    /**
     * Queues the move of a post of an enabled type to the cloud's trash and, unless the post is being deleted, marks
     * it so that its next upsert restores it.
     */
    private function trash(int $postId, string $hook, bool $mark): void
    {
        if ($postId <= 0) {
            return;
        }
        // A post hidden in the request that published it must not be sent again after its trash.
        unset($this->posts[$postId]);
        $this->guard->run($hook, function () use ($postId, $mark): void {
            if ($mark) {
                $this->visibility->hide($postId);
            }
            $this->queue->enqueue(
                CloudPostStatusJob::TYPE,
                CloudPostStatusJob::payload(EntityId::fromPostId($postId), true)
            );
        });
    }

    /**
     * Queues the cloud backfill of the posts of the types that were enabled.
     */
    private function typesChanged(mixed $old, mixed $new): void
    {
        $added = array_values(array_diff($this->types->resolve($new), $this->types->resolve($old)));
        if ($this->guard->otherSite() || [] === $added) {
            return;
        }
        $this->guard->run(CloudBackfillJob::TYPE, fn () => $this->queue->enqueue(
            CloudBackfillJob::TYPE,
            CloudBackfillJob::payload(CloudBackfillJob::POSTS, 0, $added, false)
        ));
    }
}
