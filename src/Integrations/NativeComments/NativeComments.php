<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Quelora\Comments\Domain\Posts\WordPressPosts;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a batch scan for a background import; nothing to cache.

/**
 * Reads native WordPress comments for the import (stage 4.8). WP_Comment_Query cannot page by "id greater than" nor
 * leave out the comments the import map already holds, which is what makes the import resumable; these queries do,
 * through the primary keys of `wp_comments`, `wp_posts` and the map.
 *
 * Only the columns the import needs are read: never the author's e-mail, URL, IP address or user agent.
 */
final class NativeComments
{
    /**
     * Largest batch.
     */
    private const MAX_BATCH = 500;

    /**
     * @param wpdb          $db     WordPress database access.
     * @param TableRegistry $tables Table names of the current site (the import map).
     */
    public function __construct(private wpdb $db, private TableRegistry $tables)
    {
    }

    /**
     * Up to `$limit` importable comments whose id is above `$afterId` and that the map does not hold yet, on
     * published posts of the given types, ascending by id.
     *
     * @param list<string> $postTypes Enabled post types.
     * @return list<NativeComment>
     * @throws DatabaseError
     */
    public function pending(int $afterId, array $postTypes, int $limit): array
    {
        if ([] === $postTypes) {
            return [];
        }
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT c.comment_ID, c.comment_post_ID, c.comment_parent, c.user_id, c.comment_content,
                c.comment_approved, c.comment_type, c.comment_date, c.comment_date_gmt
                FROM %i AS c
                INNER JOIN %i AS p ON p.ID = c.comment_post_ID
                LEFT JOIN %i AS m ON m.source_id = c.comment_ID
                WHERE c.comment_ID > %d AND c.comment_approved = %s AND c.comment_type IN (%s, %s)
                AND p.post_status = %s AND p.post_type IN ('
                . implode(', ', array_fill(0, count($postTypes), '%s'))
                . ') AND m.source_id IS NULL
                ORDER BY c.comment_ID LIMIT %d',
                array_merge(
                    [
                        $wpdb->comments,
                        $wpdb->posts,
                        $this->tables->name(TableRegistry::COMMENT_IMPORTS),
                        max(0, $afterId),
                        NativeComment::APPROVED,
                        ...NativeComment::TYPES,
                    ],
                    [WordPressPosts::PUBLISHED],
                    $postTypes,
                    [max(1, min(self::MAX_BATCH, $limit))]
                )
            ),
            ARRAY_A
        );
        $this->failOnError();

        return array_map([$this, 'comment'], is_array($rows) ? $rows : []);
    }

    /**
     * A comment by id, whatever its status and type (a parent the import walks through), or null.
     *
     * @throws DatabaseError
     */
    public function find(int $id): ?NativeComment
    {
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT c.comment_ID, c.comment_post_ID, c.comment_parent, c.user_id, c.comment_content,
                c.comment_approved, c.comment_type, c.comment_date, c.comment_date_gmt
                FROM %i AS c WHERE c.comment_ID = %d',
                $wpdb->comments,
                $id
            ),
            ARRAY_A
        );
        $this->failOnError();

        return is_array($row) ? $this->comment($row) : null;
    }

    /**
     * The import's progress over the importable comments of published posts of the given types.
     *
     * @param list<string> $postTypes Enabled post types.
     * @throws DatabaseError
     */
    public function progress(array $postTypes): ImportProgress
    {
        if ([] === $postTypes) {
            return new ImportProgress(0, 0, 0);
        }
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS importable, COUNT(m.comment_id) AS imported,
                COALESCE(SUM(m.source_id IS NOT NULL AND m.comment_id IS NULL), 0) AS skipped
                FROM %i AS c
                INNER JOIN %i AS p ON p.ID = c.comment_post_ID
                LEFT JOIN %i AS m ON m.source_id = c.comment_ID
                WHERE c.comment_approved = %s AND c.comment_type IN (%s, %s)
                AND p.post_status = %s AND p.post_type IN ('
                . implode(', ', array_fill(0, count($postTypes), '%s'))
                . ')',
                array_merge(
                    [
                        $wpdb->comments,
                        $wpdb->posts,
                        $this->tables->name(TableRegistry::COMMENT_IMPORTS),
                        NativeComment::APPROVED,
                        ...NativeComment::TYPES,
                    ],
                    [WordPressPosts::PUBLISHED],
                    $postTypes
                )
            ),
            ARRAY_A
        );
        $this->failOnError();

        return new ImportProgress(
            (int) ($row['importable'] ?? 0),
            (int) ($row['imported'] ?? 0),
            (int) ($row['skipped'] ?? 0)
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function comment(array $row): NativeComment
    {
        return new NativeComment(
            id: (int) ($row['comment_ID'] ?? 0),
            postId: (int) ($row['comment_post_ID'] ?? 0),
            parentId: (int) ($row['comment_parent'] ?? 0),
            userId: (int) ($row['user_id'] ?? 0),
            content: (string) ($row['comment_content'] ?? ''),
            approved: (string) ($row['comment_approved'] ?? ''),
            type: (string) ($row['comment_type'] ?? ''),
            createdMs: self::createdMs(
                (string) ($row['comment_date_gmt'] ?? ''),
                (string) ($row['comment_date'] ?? '')
            )
        );
    }

    /**
     * The creation time: `comment_date_gmt`, or `comment_date` in the site's time zone when the GMT date is empty
     * (comments imported by some tools carry only the local date).
     */
    private static function createdMs(string $gmt, string $local): int
    {
        if ('' === $gmt || str_starts_with($gmt, '0000-00-00')) {
            $gmt = '' === $local || str_starts_with($local, '0000-00-00')
                ? '1970-01-01 00:00:00'
                : get_gmt_from_date($local);
        }
        $time = strtotime($gmt . ' UTC');

        return false === $time ? 0 : max(0, $time) * 1000;
    }

    /**
     * @throws DatabaseError When the last statement failed.
     */
    private function failOnError(): void
    {
        $wpdb = $this->db;
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
            throw new DatabaseError(sprintf('Could not read %1$s: %2$s', $wpdb->comments, $wpdb->last_error));
        }
    }
}
// phpcs:enable
