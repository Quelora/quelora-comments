<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Stats;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; the statistics need the current rows.

/**
 * The posts side of the admin statistics (specs/admin-api.md T1 totals, T2 list): posts selected by their creation
 * date, read through the `created_at` index (migration 3).
 */
final class PostStatsQuery extends Repository
{
    /** Columns the T2 list may be sorted by (the stats table's sortable columns). */
    public const SORT_COLUMNS = ['title', 'created_at', 'viewsCount', 'likesCount', 'commentCount', 'sharesCount'];

    /**
     * The posts created within inclusive bounds, in any deletion state, and the sums of their counters (T1: the
     * original counted the comments, likes and shares of the posts created in the range, decision D54).
     *
     * @param string $from Earliest `created_at`, `datetime(3)` UTC.
     * @param string $to   Latest `created_at`.
     * @return array{posts: int, comments: int, likes: int, shares: int}
     * @throws DatabaseError
     */
    public function totals(string $from, string $to): array
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS posts, COALESCE(SUM(commentCount), 0) AS comments,
                COALESCE(SUM(likesCount), 0) AS likes, COALESCE(SUM(sharesCount), 0) AS shares
                FROM %i WHERE created_at >= %s AND created_at <= %s',
                $table,
                $from,
                $to
            ),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table) ?? [];

        return [
            'posts' => (int) ($row['posts'] ?? 0),
            'comments' => (int) ($row['comments'] ?? 0),
            'likes' => (int) ($row['likes'] ?? 0),
            'shares' => (int) ($row['shares'] ?? 0),
        ];
    }

    /**
     * Number of active posts created within inclusive bounds (T2).
     *
     * @throws DatabaseError
     */
    public function countActive(string $from, string $to): int
    {
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE deletion_status = %s AND created_at >= %s AND created_at <= %s',
                $table,
                PostRecord::STATUS_ACTIVE,
                $from,
                $to
            )
        );
        $this->failOn(true, $table, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of the active posts created within inclusive bounds, in the order of one column with `_id` in the same
     * direction as tie-breaker (T2, as the original's `{[sortBy]: dir, _id: dir}`). The direction is chosen in SQL
     * (a `CASE` per direction), so the statement stays a single prepared literal.
     *
     * @param string $sortColumn One of SORT_COLUMNS.
     * @return list<PostRecord>
     * @throws DatabaseError
     * @throws \InvalidArgumentException When the column is unknown (a programming error).
     */
    public function pageActive(
        string $from,
        string $to,
        string $sortColumn,
        bool $ascending,
        int $offset,
        int $limit
    ): array {
        Guard::oneOf('sort column', $sortColumn, self::SORT_COLUMNS);
        $table = $this->table(TableRegistry::POSTS);
        $wpdb = $this->db;
        $up = $ascending ? 1 : 0;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE deletion_status = %s AND created_at >= %s AND created_at <= %s
                ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC,
                CASE WHEN %d = 1 THEN _id END ASC, CASE WHEN %d = 0 THEN _id END DESC
                LIMIT %d OFFSET %d',
                $table,
                PostRecord::STATUS_ACTIVE,
                $from,
                $to,
                $up,
                $sortColumn,
                $up,
                $sortColumn,
                $up,
                $up,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): PostRecord => PostRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }
}
// phpcs:enable
