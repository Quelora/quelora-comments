<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a one-off search the object cache could not serve.

/**
 * Finds the WordPress post behind an `entity` that has no Quelora post yet.
 *
 * The widget only sends the entity, `substr(sha256("post-{ID}"), 0, 24)` (specs/identifiers.md), and a hash cannot be
 * inverted. Rows are created on publish and by the backfill (decision D73), so a published post lacks one only while
 * a backfill runs; then the database computes the hash of every published post of the enabled types and compares
 * (SHA2() exists on every supported MySQL and MariaDB). That is a scan of the `type_status_date` index, so only
 * authenticated writes use it as a fallback; reads answer "not found", and every later request finds the row by
 * its unique `entity`.
 */
final class EntityLookup
{
    /**
     * @param wpdb $db WordPress database access.
     */
    public function __construct(private wpdb $db)
    {
    }

    /**
     * Id of the published post of one of the types whose entity this is, or null.
     *
     * @param list<string> $postTypes Enabled post types.
     * @throws DatabaseError
     */
    public function publishedPostId(string $entity, array $postTypes): ?int
    {
        $entity = Guard::objectId($entity);
        if ([] === $postTypes) {
            return null;
        }
        $wpdb = $this->db;
        $id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM %i WHERE post_status = %s AND post_type IN ("
                . implode(', ', array_fill(0, count($postTypes), '%s'))
                . ") AND LEFT(SHA2(CONCAT('post-', ID), 256), 24) = %s ORDER BY ID LIMIT 1",
                $wpdb->posts,
                WordPressPosts::PUBLISHED,
                ...[...$postTypes, $entity]
            )
        );
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
            throw new DatabaseError(sprintf('Could not search %1$s: %2$s', $wpdb->posts, $wpdb->last_error));
        }

        return null === $id ? null : (int) $id;
    }
    /**
     * Id of the WordPress post, of any type and status, whose entity this is, or null. Permission checks use it: a
     * draft or a private post has no Quelora post yet, and is still someone's to edit.
     *
     * @throws DatabaseError
     */
    public function anyPostId(string $entity): ?int
    {
        $entity = Guard::objectId($entity);
        $wpdb = $this->db;
        $id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM %i WHERE LEFT(SHA2(CONCAT('post-', ID), 256), 24) = %s ORDER BY ID LIMIT 1",
                $wpdb->posts,
                $entity
            )
        );
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
            throw new DatabaseError(sprintf('Could not search %1$s: %2$s', $wpdb->posts, $wpdb->last_error));
        }

        return null === $id ? null : (int) $id;
    }
}
// phpcs:enable
