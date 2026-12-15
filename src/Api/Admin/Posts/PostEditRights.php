<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Domain\Posts\EntityLookup;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;

/**
 * Who may read and change a post's comment settings (decision D47, specs/admin-api.md P2, P3): whoever may edit the
 * WordPress post behind its entity (`edit_post`). An entity without a WordPress post (a Quelora post imported or
 * created through the API, or none yet) needs `edit_posts`, which the routes require of everyone.
 *
 * The WordPress post is the stored post's link, or, for an entity without a Quelora post yet, the published post of
 * any type and status whose entity it is (EntityLookup::anyPostId, a scan used only here and by writes): another
 * author's draft has no Quelora post yet and stays theirs.
 */
final class PostEditRights
{
    /**
     * @param PostRepository $posts  Quelora posts.
     * @param EntityLookup   $lookup Finds the WordPress post of an entity without a row.
     */
    public function __construct(
        private PostRepository $posts,
        private EntityLookup $lookup
    ) {
    }

    /**
     * Whether the current user may edit the comment settings of the post with this entity.
     *
     * @param string|null $entity A valid entity, or null when the request names none (it is then refused by the
     *                            route with its own error, after the route's capability).
     */
    public function allows(?string $entity): bool
    {
        if (null === $entity) {
            return true;
        }
        try {
            $wpPostId = $this->wpPostOf($entity);
        } catch (DatabaseError) {
            // Without the answer the post cannot be told apart from one the user may not edit.
            return false;
        }

        return null === $wpPostId || current_user_can('edit_post', $wpPostId);
    }

    /**
     * The WordPress post behind an entity, or null. A stored row without a link (one created for a post whose type
     * is not enabled, for example) is checked against the post its entity derives from, if any: otherwise anyone with
     * `edit_posts` could change the settings of a post they may not edit once the first save had created the row.
     *
     * @throws DatabaseError
     */
    private function wpPostOf(string $entity): ?int
    {
        $stored = $this->posts->findByEntity($entity);
        if (null !== $stored && null !== $stored->wpPostId) {
            return $stored->wpPostId;
        }

        return $this->lookup->anyPostId($entity);
    }
}
