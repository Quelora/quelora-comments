<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; moderators need the current rows.

/**
 * The admin users list (specs/admin-api.md U1): the profiles linked to a WordPress user (decision D2: commenters are
 * WordPress users; a deleted user's anonymized profile and an imported unlinked one are left out), optionally only
 * those whose `name`, `given_name` or `family_name` contains a phrase, counted and paged by offset as the original's
 * `skip`/`limit`, in the order of one column with `_id` descending as tie-breaker.
 *
 * The phrase is matched as a plain substring, ignoring case and accents (the original passed it to MongoDB as a
 * case-insensitive regular expression). It is sent hex-encoded (SearchText), so any text is a valid phrase. `name`
 * is stored with a binary collation, so it is compared as utf8mb4 text.
 */
final class ProfileListQuery extends Repository
{
    /** Columns the list may be sorted by: the stored fields of the users list's projection (ProfileRow). */
    public const SORT_COLUMNS = [
        'created_at',
        'updated_at',
        'name',
        'given_name',
        'family_name',
        'email',
        'bookmarksCount',
        'commentsCount',
        'followersCount',
        'followingCount',
        'likesCount',
        'sharesCount',
        'lastActivityViewed',
    ];

    /**
     * Number of profiles matching the phrase.
     *
     * @param string $search Phrase one of the names contains; '' for any.
     * @throws DatabaseError
     */
    public function count(string $search): int
    {
        $table = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $like = SearchText::contains($wpdb, $search);
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE wp_user_id IS NOT NULL AND (%s = ''
                OR CONVERT(name USING utf8mb4) LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                OR given_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                OR family_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)",
                $table,
                $like,
                $like,
                $like,
                $like
            )
        );
        $this->failOn(true, $table, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of the profiles matching the phrase. The direction is chosen in SQL (a `CASE` per direction), so the
     * statement stays a single prepared literal.
     *
     * @param string $search     Phrase one of the names contains; '' for any.
     * @param string $sortColumn One of SORT_COLUMNS.
     * @param bool   $ascending  Order of the sort column; ties are always `_id` descending.
     * @return list<ProfileRecord>
     * @throws DatabaseError
     */
    public function page(string $search, string $sortColumn, bool $ascending, int $offset, int $limit): array
    {
        Guard::oneOf('sort column', $sortColumn, self::SORT_COLUMNS);
        $table = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $like = SearchText::contains($wpdb, $search);
        $direction = $ascending ? 1 : 0;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE wp_user_id IS NOT NULL AND (%s = ''
                OR CONVERT(name USING utf8mb4) LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                OR given_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                OR family_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC, _id DESC
                LIMIT %d OFFSET %d",
                $table,
                $like,
                $like,
                $like,
                $like,
                $direction,
                $sortColumn,
                $direction,
                $sortColumn,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): ProfileRecord => ProfileRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }
}
// phpcs:enable
