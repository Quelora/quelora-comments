<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Posts;

use Quelora\Comments\Domain\Posts\CommentCount;
use Quelora\Comments\Domain\Posts\CommentCountSource;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\EntityId;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read once per page for its listed posts.

/**
 * The comment counts of WordPress posts in local mode (task 3.15): `commentCount` of their active Quelora posts, found
 * by `entity` (specs/identifiers.md), and the sort of the posts list by that count.
 *
 * A post without an active Quelora post (never published, or trashed in Quelora, decision D9) has no Quelora comments
 * to show: its count is 0 and the admin app has nothing to open for it.
 */
final class PostCommentCounts extends Repository implements CommentCountSource
{
    /**
     * Posts read per query. A posts list shows at most 999 rows a page, so a page is always one query.
     */
    public const CHUNK = 1000;

    /** The alias of the joined table in the sorted posts query. */
    private const ALIAS = 'quelora_counts';

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function counts(array $postIds): array
    {
        $counts = [];
        $table = $this->table(TableRegistry::POSTS);
        foreach (array_chunk($postIds, self::CHUNK) as $chunk) {
            $entities = [];
            foreach ($chunk as $postId) {
                $entities[EntityId::fromPostId($postId)] = $postId;
                $counts[$postId] = new CommentCount(0);
            }
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT _id, entity, commentCount FROM %i WHERE deletion_status = %s AND entity IN ('
                    . implode(', ', array_fill(0, count($entities), '%s')) . ')',
                    array_merge([$table, PostRecord::STATUS_ACTIVE], array_keys($entities))
                ),
                ARRAY_A
            );
            foreach ($this->allRows($rows, $table) as $row) {
                $postId = $entities[(string) $row['entity']] ?? null;
                if (null !== $postId) {
                    $counts[$postId] = new CommentCount(max(0, (int) $row['commentCount']), (string) $row['_id']);
                }
            }
        }

        return $counts;
    }

    /**
     * Whether the site has at least a number of comments and replies. Reads that many rows at most.
     */
    public function atLeast(int $number): bool
    {
        $wpdb = $this->db;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM (SELECT _id FROM %i LIMIT %d) AS found',
                $this->table(TableRegistry::COMMENTS),
                $number
            )
        );

        return (int) $found >= $number;
    }

    /**
     * The JOIN clause that brings each WordPress post's active Quelora post into a posts query, for sorting by its
     * count. The entity is derived in SQL as EntityLookup derives it, converted to the column's character set so the
     * unique `entity` index finds the row.
     */
    public function sortJoin(): string
    {
        $wpdb = $this->db;

        return ' ' . $wpdb->prepare(
            "LEFT JOIN %i AS %i ON %i.entity = CONVERT(LEFT(SHA2(CONCAT('post-', %i.ID), 256), 24) USING ascii)"
            . ' COLLATE ascii_bin AND %i.deletion_status = %s',
            $this->table(TableRegistry::POSTS),
            self::ALIAS,
            self::ALIAS,
            $wpdb->posts,
            self::ALIAS,
            PostRecord::STATUS_ACTIVE
        );
    }

    /**
     * The ORDER BY clause of that sort: by count, posts without a Quelora post as 0, then by id in the same direction
     * so pages do not overlap.
     *
     * @param bool $ascending Fewest comments first.
     */
    public function sortOrder(bool $ascending): string
    {
        $wpdb = $this->db;
        $direction = $ascending ? 'ASC' : 'DESC';

        return $wpdb->prepare('COALESCE(%i.commentCount, 0) ', self::ALIAS) . $direction
            . $wpdb->prepare(', %i.ID ', $wpdb->posts) . $direction;
    }
}
// phpcs:enable
