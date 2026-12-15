<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; moderators need the current rows.

/**
 * What a member wrote, for the users screen's modal (specs/admin-api.md U2, U3): the comments and replies of one
 * `author` id on the site's posts, whatever their visibility and their post's trash state, as the original's
 * "comments by author on any post of the tenant". A comment whose post row is gone is left out, as the original's
 * `post: {$in: postIds}` left it out.
 */
final class AuthorCommentsQuery extends Repository
{
    /**
     * Number of the author's comments whose text contains a phrase.
     *
     * @param string $search Phrase the text contains, ignoring case and accents (sent hex-encoded, SearchText, so any
     *                       text is valid); '' for any.
     * @throws DatabaseError
     */
    public function count(string $author, string $search): int
    {
        $comments = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $pattern = SearchText::contains($wpdb, $search);
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i AS c INNER JOIN %i AS p ON p._id = c.post
                WHERE c.author = %s
                AND (%s = '' OR c.text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)",
                $comments,
                $this->table(TableRegistry::POSTS),
                $author,
                $pattern,
                $pattern
            )
        );
        $this->failOn(true, $comments, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of the author's comments whose text contains a phrase, newest first (`_id` descending between equal
     * dates).
     *
     * @param string $search Phrase the text contains; '' for any.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function page(string $author, string $search, int $offset, int $limit): array
    {
        $comments = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $pattern = SearchText::contains($wpdb, $search);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT c.* FROM %i AS c INNER JOIN %i AS p ON p._id = c.post
                WHERE c.author = %s
                AND (%s = '' OR c.text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY c.created_at DESC, c._id DESC LIMIT %d OFFSET %d",
                $comments,
                $this->table(TableRegistry::POSTS),
                $author,
                $pattern,
                $pattern,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): CommentRecord => CommentRecord::fromRow($row),
            $this->allRows($rows, $comments)
        );
    }

    /**
     * The author's totals and comments per UTC day (dates are stored in UTC), optionally only for comments created
     * within inclusive bounds.
     *
     * @param string|null $from Earliest `created_at` (`datetime(3)`, UTC), or null; the bounds apply only together.
     * @param string|null $to   Latest `created_at`, or null.
     * @return array{comments: int, likes: int, replies: int, days: list<array{date: string, count: int}>}
     * @throws DatabaseError
     */
    public function stats(string $author, ?string $from, ?string $to): array
    {
        $comments = $this->table(TableRegistry::COMMENTS);
        $posts = $this->table(TableRegistry::POSTS);
        $ranged = null !== $from && null !== $to ? 1 : 0;
        // Valid datetimes even when the range does not apply: MySQL 8 refuses to compare created_at with ''.
        $from ??= SqlDateTime::EARLIEST;
        $to ??= SqlDateTime::LATEST;
        $wpdb = $this->db;
        $totals = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS comments, COALESCE(SUM(c.likesCount), 0) AS likes,
                COALESCE(SUM(c.repliesCount), 0) AS replies
                FROM %i AS c INNER JOIN %i AS p ON p._id = c.post
                WHERE c.author = %s AND (%d = 0 OR (c.created_at >= %s AND c.created_at <= %s))',
                $comments,
                $posts,
                $author,
                $ranged,
                $from,
                $to
            ),
            ARRAY_A
        );
        $totals = $this->oneRow($totals, $comments) ?? [];
        $days = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE(c.created_at) AS day, COUNT(*) AS comments
                FROM %i AS c INNER JOIN %i AS p ON p._id = c.post
                WHERE c.author = %s AND (%d = 0 OR (c.created_at >= %s AND c.created_at <= %s))
                GROUP BY DATE(c.created_at) ORDER BY day ASC',
                $comments,
                $posts,
                $author,
                $ranged,
                $from,
                $to
            ),
            ARRAY_A
        );

        return [
            'comments' => (int) ($totals['comments'] ?? 0),
            'likes' => (int) ($totals['likes'] ?? 0),
            'replies' => (int) ($totals['replies'] ?? 0),
            'days' => array_map(
                static fn (array $row): array => ['date' => (string) $row['day'], 'count' => (int) $row['comments']],
                $this->allRows($days, $comments)
            ),
        ];
    }
}
// phpcs:enable
