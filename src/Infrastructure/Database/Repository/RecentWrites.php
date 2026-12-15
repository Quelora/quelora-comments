<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use Quelora\Comments\Infrastructure\Http\RateLimit\WriteHistory;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; a rate limit must see fresh rows.

/**
 * Counts the rows a user created recently, across every table a public write adds rows to: comments and replies,
 * likes, bookmarks, shares, blocks, report entries, follows and follow requests. Each table has an index that
 * starts with the owner's profile id, so a count reads only that user's newest index entries.
 *
 * The user's counted events (decision D88), when the route has them, are read in the statement that finds the
 * profile, so a write costs the same two statements with or without them.
 */
final class RecentWrites extends Repository implements WriteHistory
{
    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function countSince(string $author, array $since, array $events = []): array
    {
        [$profileId, $eventCounts] = $this->profileAndEvents($author, $events);
        // No profile yet: the user never wrote anything.
        $rows = !is_string($profileId) || [] === $since
            ? array_fill(0, count($since), 0)
            : $this->counts($profileId, $since);

        return array_map(
            static fn (int $index): int => $rows[$index] + ($eventCounts[$index] ?? 0),
            array_keys($since)
        );
    }

    /**
     * The user's profile id and the events counted in each window, in one statement: the profile lookup and one
     * primary-key lookup of the rate events table per window, as scalar subqueries, so the row exists even when
     * the profile does not.
     *
     * @param list<RateWindow> $events
     * @return array{mixed, list<int>}
     * @throws DatabaseError
     */
    private function profileAndEvents(string $author, array $events): array
    {
        $profiles = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        if ([] === $events) {
            $profileId = $wpdb->get_var($wpdb->prepare('SELECT _id FROM %i WHERE author = %s', $profiles, $author));
            $this->failOn(true, $profiles, 'read from');

            return [$profileId, []];
        }
        $table = $this->table(TableRegistry::RATE_EVENTS);
        $arguments = [$profiles, $author];
        foreach ($events as $index => $window) {
            array_push($arguments, $table, $window->bucket, $window->start, 'window_' . $index);
        }
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- four per window, above.
            $wpdb->prepare(
                'SELECT (SELECT _id FROM %i WHERE author = %s) AS profile_id, ' . implode(
                    ', ',
                    array_fill(
                        0,
                        count($events),
                        '(SELECT event_count FROM %i WHERE bucket = %s AND window_start = %d) AS %i'
                    )
                ),
                $arguments
            ),
            ARRAY_A
        );
        $this->failOn(true, $profiles, 'read from');
        $row = is_array($row) ? $row : [];

        return [$row['profile_id'] ?? null, RateEventRepository::windowCounts($row, count($events))];
    }

    /**
     * Rows the profile created at or after each instant, in one query: the rows since the earliest instant, each
     * counted for every instant it is not older than.
     *
     * @param non-empty-list<int> $since Instants in epoch milliseconds.
     * @return list<int>
     * @throws DatabaseError
     */
    private function counts(string $profileId, array $since): array
    {
        $from = SqlDateTime::fromMilliseconds(min($since));
        $instants = array_map(static fn (int $instant): string => SqlDateTime::fromMilliseconds($instant), $since);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per instant, added above.
            $wpdb->prepare(
                'SELECT '
                . implode(', ', array_fill(0, count($instants), 'COALESCE(SUM(recent.created_at >= %s), 0)'))
                . ' FROM (
                    SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE blocker_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE follower_id = %s AND created_at >= %s
                    UNION ALL SELECT created_at FROM %i WHERE profile_id = %s AND created_at >= %s
                ) AS recent',
                array_merge($instants, [
                    $this->table(TableRegistry::COMMENTS),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_LIKES),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_BOOKMARKS),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_SHARES),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_BLOCKS),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::REPORT_ENTRIES),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_FOLLOWERS),
                    $profileId,
                    $from,
                    $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS),
                    $profileId,
                    $from,
                ])
            ),
            ARRAY_N
        );
        $this->failOn(true, $this->table(TableRegistry::COMMENTS), 'read from');
        $row = is_array($row) ? $row : [];

        return array_map(
            static fn (int $index): int => is_numeric($row[$index] ?? null) ? (int) $row[$index] : 0,
            array_keys($since)
        );
    }
}
