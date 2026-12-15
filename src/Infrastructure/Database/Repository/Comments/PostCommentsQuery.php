<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; moderators need the current rows.

/**
 * The moderation view of a post's comments (specs/admin-api.md P6): its visible top-level comments, newest first,
 * optionally only those whose text contains a phrase, of one author or older than a cursor, counted and paged by
 * offset as the original's `skip`/`limit`.
 *
 * The phrase is matched as a plain substring, ignoring case and accents; the original passed it to MongoDB as a
 * regular expression. The phrase and the author are sent hex-encoded (SearchText), so any text is a valid filter:
 * an author that is no member's id finds nothing.
 */
final class PostCommentsQuery extends Repository
{
    /**
     * Number of comments matching the filters.
     *
     * @param string      $search   Phrase the text contains; '' for any.
     * @param string      $author   The author's `author` id; '' for any.
     * @param string|null $beforeId Only comments with a smaller `_id`; null for all.
     * @throws DatabaseError
     */
    public function count(string $postId, string $search, string $author, ?string $beforeId): int
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $pattern = SearchText::contains($wpdb, $search);
        $authorHex = SearchText::hex($author);
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE post = %s AND parent IS NULL AND visible = 1
                AND (%s = '' OR text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                AND (%s = '' OR author = CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_bin) AND _id < %s",
                $table,
                Guard::objectId($postId),
                $pattern,
                $pattern,
                $authorHex,
                $authorHex,
                self::bound($beforeId)
            )
        );
        $this->failOn(true, $table, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of the comments matching the filters, `_id` descending.
     *
     * @param string      $search   Phrase the text contains; '' for any.
     * @param string      $author   The author's `author` id; '' for any.
     * @param string|null $beforeId Only comments with a smaller `_id`; null for all.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function page(
        string $postId,
        string $search,
        string $author,
        ?string $beforeId,
        int $offset,
        int $limit
    ): array {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $pattern = SearchText::contains($wpdb, $search);
        $authorHex = SearchText::hex($author);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE post = %s AND parent IS NULL AND visible = 1
                AND (%s = '' OR text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                AND (%s = '' OR author = CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_bin) AND _id < %s
                ORDER BY _id DESC LIMIT %d OFFSET %d",
                $table,
                Guard::objectId($postId),
                $pattern,
                $pattern,
                $authorHex,
                $authorHex,
                self::bound($beforeId),
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): CommentRecord => CommentRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The `_id` upper bound: the cursor, or `~`, which sorts after every hex digit in ascii_bin.
     */
    private static function bound(?string $beforeId): string
    {
        return null === $beforeId ? '~' : Guard::objectId($beforeId);
    }
}
// phpcs:enable
