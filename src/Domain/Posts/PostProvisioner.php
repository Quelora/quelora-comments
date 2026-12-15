<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Infrastructure\Id\InvalidObjectId;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use WP_Post;

/**
 * Creates Quelora posts from WordPress posts: `PostRepository::ensureForWpPost` of specs/data-model.md §3.3, the
 * local replacement of the cloud sync (`batchUpsertNodes`).
 *
 * A post is created when it is published (PostSync) and, for posts published before, by the backfill job (decision
 * D73). Only published posts of the enabled post types (decision D40) qualify. A new post stores `config = {}`: the
 * effective configuration is resolved when it is read (decision D71, EffectivePostConfig).
 *
 * One exception: comment settings saved from the post editor before the post is published (specs/admin-ui-porting.md
 * §4.7) need a Quelora post to hold them, which ensureForEditing() creates for the draft, linked to it but without a
 * `link`. Publishing the draft later finds that post by its entity and completes it (ensureForWpPost), so its
 * settings stay.
 */
final class PostProvisioner
{
    /** Statuses of a post that is still being written, whose settings the post editor may save (ensureForEditing). */
    private const UNPUBLISHED = ['draft', 'auto-draft', 'pending', 'future', 'private'];

    /**
     * @param PostRepository    $posts     Quelora posts.
     * @param WordPressPosts    $wordPress WordPress posts.
     * @param EntityLookup      $lookup    Finds the WordPress post of an entity without a row.
     * @param EnabledPostTypes  $types     Post types that take comments.
     * @param ObjectIdGenerator $ids       `_id` source.
     * @param Clock             $clock     Time of the stored dates.
     */
    public function __construct(
        private PostRepository $posts,
        private WordPressPosts $wordPress,
        private EntityLookup $lookup,
        private EnabledPostTypes $types,
        private ObjectIdGenerator $ids,
        private Clock $clock
    ) {
    }

    /**
     * The Quelora post an authenticated write to this entity needs: the stored one (whatever its deletion status,
     * which the caller checks), or a new one when the entity is a published post of an enabled type. Null otherwise.
     *
     * Only writes call this: a post without a row is one the backfill has not reached yet, and the entity lookup
     * behind it scans the posts table (EntityLookup). Reads find posts by entity and answer "not found" instead.
     *
     * @throws InvalidObjectId When the entity is not 24 hexadecimal characters.
     * @throws DatabaseError
     */
    public function ensureForEntity(string $entity): ?PostRecord
    {
        $stored = $this->posts->findByEntity($entity);
        if (null !== $stored) {
            return $stored;
        }
        $wpPostId = $this->lookup->publishedPostId($entity, $this->types->all());
        $wpPost = null === $wpPostId ? null : $this->wordPress->find($wpPostId);

        return null === $wpPost ? null : $this->ensureForWpPost($wpPost);
    }

    /**
     * The Quelora post a save of the post form needs: ensureForEntity()'s, or, for a post of an enabled type that is
     * not published yet (a draft, a scheduled or a private post), a new one linked to it. The new post has the
     * draft's content but no `link`, which the draft does not have yet (publishing sets it); its `reference`, set on
     * insert only, is the draft's permalink, WordPress's `?p=` address of the post. Null when the entity is no such
     * post.
     *
     * Only the admin API's post form calls this, after checking that the user may edit the post (decision D47).
     *
     * @throws InvalidObjectId When the entity is not 24 hexadecimal characters.
     * @throws DatabaseError
     */
    public function ensureForEditing(string $entity): ?PostRecord
    {
        $post = $this->ensureForEntity($entity);
        if (null !== $post) {
            return $post;
        }
        $wpPostId = $this->lookup->anyPostId($entity);
        $wpPost = null === $wpPostId ? null : $this->wordPress->find($wpPostId);
        if (
            null === $wpPost
            || !in_array($wpPost->post_status, self::UNPUBLISHED, true)
            || !$this->types->isEnabled($wpPost->post_type)
        ) {
            return null;
        }

        return $this->create($wpPost, $entity, false);
    }

    /**
     * `ensureForWpPost`: creates the Quelora post of a published post of an enabled type, or refreshes the stored
     * one's content. Null when the post does not qualify and has no Quelora post.
     *
     * @throws DatabaseError
     */
    public function ensureForWpPost(WP_Post $wpPost): ?PostRecord
    {
        $entity = EntityId::fromPostId($wpPost->ID);
        $stored = $this->posts->findByEntity($entity);
        if (null !== $stored) {
            return $this->posts->updateContent($stored, $this->wordPress->content($wpPost), $wpPost->ID);
        }
        if (!$this->qualifies($wpPost)) {
            return null;
        }

        return $this->create($wpPost, $entity, true);
    }

    /**
     * Whether a WordPress post takes comments.
     */
    public function qualifies(WP_Post $wpPost): bool
    {
        return WordPressPosts::PUBLISHED === $wpPost->post_status && $this->types->isEnabled($wpPost->post_type);
    }

    /**
     * Inserts the row; a request that inserted it first wins, and its row is returned. A post that is not published
     * gets no `link` until it is. An auto-draft's "Auto Draft" is not a title.
     *
     * @throws DuplicateRow  When the insert collides and the colliding row cannot be read.
     * @throws DatabaseError
     */
    private function create(WP_Post $wpPost, string $entity, bool $published): PostRecord
    {
        $content = $this->wordPress->content($wpPost);
        $link = $published ? $content->link : null;
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $post = new PostRecord(
            id: $this->ids->generate(),
            entity: $entity,
            config: [],
            createdAt: $now,
            updatedAt: $now,
            // The cloud sync set `reference` to the permalink on insert only: a draft's is its `?p=` address.
            reference: $content->link,
            title: 'auto-draft' === $wpPost->post_status ? null : $content->title,
            link: $link,
            type: $content->type,
            description: $content->description,
            image: $content->image,
            metadata: $content->metadata(),
            wpPostId: $wpPost->ID
        );
        try {
            $this->posts->insert($post);

            return $post;
        } catch (DuplicateRow $duplicate) {
            $winner = 'wp_post_id' === $duplicate->key()
                ? $this->posts->findByWpPostId($wpPost->ID)
                : $this->posts->findByEntity($entity);
            if (null === $winner) {
                throw $duplicate;
            }

            return $winner;
        }
    }
}
