<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a batch scan for a background job; nothing to cache.

/**
 * Walks the published posts of the enabled types in id order, for the backfill of Quelora posts (decision D73).
 *
 * WP_Query cannot page by "id greater than", which is what makes the backfill resumable from a stored cursor; this
 * query uses the `type_status_date` index of `wp_posts` and reads ids only.
 */
final class PublishedPostIds
{
    /**
     * @param wpdb $db WordPress database access.
     */
    public function __construct(private wpdb $db)
    {
    }

    /**
     * Number of published posts of the types (the status screen's measure of what the backfill must cover).
     *
     * @param list<string> $postTypes Enabled post types.
     * @throws DatabaseError
     */
    public function count(array $postTypes): int
    {
        if ([] === $postTypes) {
            return 0;
        }
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE post_status = %s AND post_type IN ('
                . implode(', ', array_fill(0, count($postTypes), '%s'))
                . ')',
                array_merge([$wpdb->posts, WordPressPosts::PUBLISHED], $postTypes)
            )
        );
        $this->failOnError();

        return (int) $count;
    }

    /**
     * Ids of up to `$limit` published posts of the types whose id is above `$afterId`, ascending.
     *
     * @param list<string> $postTypes Enabled post types.
     * @return list<int>
     * @throws DatabaseError
     */
    public function after(int $afterId, array $postTypes, int $limit): array
    {
        if ([] === $postTypes || $limit < 1) {
            return [];
        }
        $wpdb = $this->db;
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT ID FROM %i WHERE post_status = %s AND post_type IN ('
                . implode(', ', array_fill(0, count($postTypes), '%s'))
                . ') AND ID > %d ORDER BY ID LIMIT %d',
                array_merge([$wpdb->posts, WordPressPosts::PUBLISHED], $postTypes, [$afterId, $limit])
            )
        );
        $this->failOnError();

        return array_map('intval', $ids);
    }

    /**
     * @throws DatabaseError When the last statement failed.
     */
    private function failOnError(): void
    {
        $wpdb = $this->db;
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
            throw new DatabaseError(sprintf('Could not read %1$s: %2$s', $wpdb->posts, $wpdb->last_error));
        }
    }
}
// phpcs:enable
