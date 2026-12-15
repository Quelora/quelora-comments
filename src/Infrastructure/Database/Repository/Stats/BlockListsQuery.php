<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Stats;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; the blocks cache what they render.

/**
 * The site-wide lists of the WordPress blocks (task 11.2, specs/blocks.md §5, §8), one statement each.
 *
 * - Only visible comments (`visible = 1`: never hidden, deleted or erased).
 * - Only posts the public API serves and a visitor can open: an active Quelora post (D9) linked to a WordPress post
 *   of an enabled type that is published without a password (PostVisibility).
 * - Members as the leaderboard and the followed members' feed show them (security review S-25, audit M-4): never a
 *   banned or erased member, nor one who shows their activity to nobody (`onlyme`); the top commenters also need a
 *   WordPress account, as the leaderboard does.
 *
 * Pictures are read only when they are web addresses: a `data:` picture is never put in a page.
 */
final class BlockListsQuery extends Repository
{
    /** The activity setting that keeps a member out of the lists. */
    private const PRIVATE_ACTIVITY = 'onlyme';

    /** The WordPress status of a public post. */
    private const PUBLISHED = 'publish';

    /** Characters of a comment's text read for its excerpt: enough for the longest excerpt a block shows. */
    public const EXCERPT_CHARS = 1000;

    /**
     * The newest visible comments and replies on public posts, by members who may be listed, newest first.
     *
     * @param list<string> $types The enabled post types.
     * @return list<array{_id: string, entity: string, parent: ?string, excerpt: string, created_at: string,
     *                    name: string, picture: ?string, wp_post_id: int, config: ?string}>
     * @throws DatabaseError
     */
    public function recentComments(array $types, int $limit): array
    {
        if ([] === $types) {
            return [];
        }
        $comments = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT c._id, c.entity, c.parent, LEFT(c.text, %d) AS excerpt, c.created_at, r.name, '
                . 'IF(r.picture LIKE %s OR r.picture LIKE %s, r.picture, NULL) AS picture, p.wp_post_id, p.config '
                . 'FROM %i c INNER JOIN %i r ON r._id = c.profile_id INNER JOIN %i p ON p._id = c.post '
                . 'INNER JOIN %i w ON w.ID = p.wp_post_id '
                . 'WHERE c.visible = 1 AND r.isBanned = 0 AND r.isDeleted = 0 '
                . 'AND r.settings_privacy_showActivity <> %s AND p.deletion_status = %s AND w.post_status = %s '
                . "AND w.post_password = '' AND w.post_type IN (" . implode(', ', array_fill(0, count($types), '%s'))
                . ') ORDER BY c.created_at DESC, c._id DESC LIMIT %d',
                array_merge(
                    [
                        self::EXCERPT_CHARS,
                        'https://%',
                        'http://%',
                        $comments,
                        $this->table(TableRegistry::PROFILES),
                        $this->table(TableRegistry::POSTS),
                        $wpdb->posts,
                        self::PRIVATE_ACTIVITY,
                        PostRecord::STATUS_ACTIVE,
                        self::PUBLISHED,
                    ],
                    $types,
                    [self::limit($limit)]
                )
            ),
            ARRAY_A
        );

        return array_map(static fn (array $row): array => [
            '_id' => (string) $row['_id'],
            'entity' => (string) $row['entity'],
            'parent' => null === $row['parent'] ? null : (string) $row['parent'],
            'excerpt' => (string) $row['excerpt'],
            'created_at' => (string) $row['created_at'],
            'name' => (string) $row['name'],
            'picture' => null === $row['picture'] ? null : (string) $row['picture'],
            'wp_post_id' => (int) $row['wp_post_id'],
            'config' => null === $row['config'] ? null : (string) $row['config'],
        ], $this->allRows($rows, $comments));
    }

    /**
     * The public posts with the most visible comments: all time by the post's `commentCount` (D139, read on its
     * index), or within a period by counting the comments created since `$since`; ties newest `_id` first.
     *
     * @param list<string> $types The enabled post types.
     * @param string|null  $since Earliest `created_at` of the counted comments, `datetime(3)` UTC; null for all time.
     * @return list<array{entity: string, comments: int, wp_post_id: int, config: ?string}>
     * @throws DatabaseError
     */
    public function mostCommented(array $types, ?string $since, int $limit): array
    {
        if ([] === $types) {
            return [];
        }
        $posts = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        if (null === $since) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT p.entity, p.commentCount AS comments, p.wp_post_id, p.config FROM %i p '
                    . 'INNER JOIN %i w ON w.ID = p.wp_post_id WHERE p.commentCount > 0 AND p.deletion_status = %s '
                    . "AND w.post_status = %s AND w.post_password = '' AND w.post_type IN ("
                    . implode(', ', array_fill(0, count($types), '%s'))
                    . ') ORDER BY p.commentCount DESC, p._id DESC LIMIT %d',
                    array_merge(
                        [$posts, $wpdb->posts, PostRecord::STATUS_ACTIVE, self::PUBLISHED],
                        $types,
                        [self::limit($limit)]
                    )
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT p.entity, t.comments, p.wp_post_id, p.config FROM (SELECT c.post, COUNT(*) AS comments '
                    . 'FROM %i c WHERE c.created_at >= %s AND c.visible = 1 GROUP BY c.post) t '
                    . 'INNER JOIN %i p ON p._id = t.post INNER JOIN %i w ON w.ID = p.wp_post_id '
                    . "WHERE p.deletion_status = %s AND w.post_status = %s AND w.post_password = '' "
                    . 'AND w.post_type IN (' . implode(', ', array_fill(0, count($types), '%s'))
                    . ') ORDER BY t.comments DESC, p._id DESC LIMIT %d',
                    array_merge(
                        [
                            $this->table(TableRegistry::COMMENTS),
                            $since,
                            $posts,
                            $wpdb->posts,
                            PostRecord::STATUS_ACTIVE,
                            self::PUBLISHED,
                        ],
                        $types,
                        [self::limit($limit)]
                    )
                ),
                ARRAY_A
            );
        }

        return array_map(static fn (array $row): array => [
            'entity' => (string) $row['entity'],
            'comments' => (int) $row['comments'],
            'wp_post_id' => (int) $row['wp_post_id'],
            'config' => null === $row['config'] ? null : (string) $row['config'],
        ], $this->allRows($rows, $posts));
    }

    /**
     * The members with the most visible comments: all time by the profile's `commentsCount` (read on its index), or
     * within a period by counting the comments created since `$since`; ties newest `_id` first. Counted as the
     * member's profile counts them, on every post.
     *
     * @param string|null $since Earliest `created_at` of the counted comments, `datetime(3)` UTC; null for all time.
     * @return list<array{name: string, picture: ?string, comments: int}>
     * @throws DatabaseError
     */
    public function topCommenters(?string $since, int $limit): array
    {
        $profiles = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        if (null === $since) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT r.name, IF(r.picture LIKE %s OR r.picture LIKE %s, r.picture, NULL) AS picture, '
                    . 'r.commentsCount AS comments FROM %i r WHERE r.commentsCount > 0 AND r.isBanned = 0 '
                    . 'AND r.isDeleted = 0 AND r.wp_user_id IS NOT NULL AND r.settings_privacy_showActivity <> %s '
                    . 'ORDER BY r.commentsCount DESC, r._id DESC LIMIT %d',
                    'https://%',
                    'http://%',
                    $profiles,
                    self::PRIVATE_ACTIVITY,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT r.name, IF(r.picture LIKE %s OR r.picture LIKE %s, r.picture, NULL) AS picture, '
                    . 't.comments FROM (SELECT c.profile_id, COUNT(*) AS comments FROM %i c '
                    . 'WHERE c.created_at >= %s AND c.visible = 1 GROUP BY c.profile_id) t '
                    . 'INNER JOIN %i r ON r._id = t.profile_id WHERE r.isBanned = 0 AND r.isDeleted = 0 '
                    . 'AND r.wp_user_id IS NOT NULL AND r.settings_privacy_showActivity <> %s '
                    . 'ORDER BY t.comments DESC, r._id DESC LIMIT %d',
                    'https://%',
                    'http://%',
                    $this->table(TableRegistry::COMMENTS),
                    $since,
                    $profiles,
                    self::PRIVATE_ACTIVITY,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'],
            'picture' => null === $row['picture'] ? null : (string) $row['picture'],
            'comments' => (int) $row['comments'],
        ], $this->allRows($rows, $profiles));
    }
}
// phpcs:enable
