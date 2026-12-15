<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Id\EntityId;

/**
 * Resolves what the widget sends, an `entity`, to the Quelora post and then to the WordPress post
 * (specs/identifiers.md: `quelora_posts.entity` → `wp_post_id`). Reads only: creation is PostProvisioner's.
 */
final class PostResolver
{
    /**
     * @param PostRepository $posts     Quelora posts.
     * @param WordPressPosts $wordPress WordPress posts.
     */
    public function __construct(private PostRepository $posts, private WordPressPosts $wordPress)
    {
    }

    /**
     * The Quelora post with this entity and its WordPress post, or null when no Quelora post exists.
     *
     * The WordPress post is attached only when its id still yields the entity: a link left by an import never
     * points at an unrelated post.
     *
     * @throws DatabaseError
     */
    public function resolve(string $entity): ?ResolvedPost
    {
        $post = $this->posts->findByEntity($entity);
        if (null === $post) {
            return null;
        }
        $wpPost = null === $post->wpPostId ? null : $this->wordPress->find($post->wpPostId);
        if (null !== $wpPost && EntityId::fromPostId($wpPost->ID) !== $post->entity) {
            $wpPost = null;
        }

        return new ResolvedPost($post, $wpPost);
    }
}
