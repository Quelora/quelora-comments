<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a batch scan for a background job; nothing to cache.

/**
 * Walks the users of the current site in id order, for the cloud backfill (specs/cloud-mode.md §6.4).
 *
 * WP_User_Query cannot page by "id greater than", which keeps the walk resumable from a stored cursor while users are
 * added or deleted. On multisite a user belongs to the site when they hold its capabilities meta (what
 * `get_users(['blog_id' => …])` checks).
 */
final class SiteUserIds
{
    /**
     * @param wpdb $db WordPress database access.
     */
    public function __construct(private wpdb $db)
    {
    }

    /**
     * Ids of up to `$limit` users of the site whose id is above `$afterId`, ascending.
     *
     * @return list<int>
     * @throws DatabaseError
     */
    public function after(int $afterId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $wpdb = $this->db;
        if (is_multisite()) {
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT u.ID FROM %i u INNER JOIN %i m ON m.user_id = u.ID AND m.meta_key = %s
                    WHERE u.ID > %d ORDER BY u.ID LIMIT %d',
                    $wpdb->users,
                    $wpdb->usermeta,
                    $wpdb->get_blog_prefix() . 'capabilities',
                    $afterId,
                    $limit
                )
            );
        } else {
            $ids = $wpdb->get_col(
                $wpdb->prepare('SELECT ID FROM %i WHERE ID > %d ORDER BY ID LIMIT %d', $wpdb->users, $afterId, $limit)
            );
        }
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
            throw new DatabaseError(sprintf('Could not read %1$s: %2$s', $wpdb->users, $wpdb->last_error));
        }

        return array_map('intval', $ids);
    }
}
// phpcs:enable
