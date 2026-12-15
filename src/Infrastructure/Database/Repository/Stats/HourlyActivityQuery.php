<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Stats;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; the statistics need the current rows.

/**
 * The hourly counters of the admin statistics (specs/admin-api.md T1 `statsByHour`, T3 `postStatsByHour`), counted
 * from the rows the plugin stores for each interaction rather than from the original's counters, which the plugin
 * does not keep (specs/data-model.md §2: the `Stats` and `PostStats` collections are not ported in v1):
 *
 * - `commentsAdded` and `repliesAdded`: comments and replies created in the hour, whatever became of them since
 *   (an author's deletion or a moderator's hide does not undo the addition);
 * - `likesAdded`: likes of posts and comments created in the hour that still exist; a like that was taken back
 *   leaves no row, so it is no longer counted;
 * - `sharesAdded`: shares made in the hour (every share is a row, decision D8);
 * - `likesRemoved`: always 0, since nothing records when a like is taken back.
 *
 * Hours are UTC (dates are stored in UTC), `YYYY-MM-DD HH`, ascending; hours without any interaction are left out,
 * as the original's aggregation left them out. Each statement reads one index range of `created_at` (or the post's
 * comments) and groups it, so the work is bounded by the date range (StatsRange) or the post.
 */
final class HourlyActivityQuery extends Repository
{
    /** The hour bucket as MySQL's DATE_FORMAT writes it: the original's `%Y-%m-%d %H`. */
    private const HOUR_FORMAT = '%Y-%m-%d %H';

    /**
     * The site's counters per hour within inclusive bounds.
     *
     * @param string $from Earliest `created_at`, `datetime(3)` UTC.
     * @param string $to   Latest `created_at`.
     * @return list<array{dateHour: string, likesAdded: int, likesRemoved: int, sharesAdded: int, commentsAdded: int,
     *                    repliesAdded: int}>
     * @throws DatabaseError
     */
    public function site(string $from, string $to): array
    {
        $wpdb = $this->db;
        $comments = $this->table(TableRegistry::COMMENTS);
        $likes = $this->table(TableRegistry::PROFILE_LIKES);
        $shares = $this->table(TableRegistry::PROFILE_SHARES);

        $commentRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, SUM(parent IS NULL) AS comments,
                SUM(parent IS NOT NULL) AS replies
                FROM %i WHERE created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $comments,
                $from,
                $to
            ),
            ARRAY_A
        );
        $likeRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, COUNT(*) AS likes
                FROM %i WHERE created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $likes,
                $from,
                $to
            ),
            ARRAY_A
        );
        $shareRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, COUNT(*) AS shares
                FROM %i WHERE created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $shares,
                $from,
                $to
            ),
            ARRAY_A
        );

        return self::merge(
            $this->allRows($commentRows, $comments),
            $this->allRows($likeRows, $likes),
            $this->allRows($shareRows, $shares)
        );
    }

    /**
     * One post's counters per hour within inclusive bounds: its comments and replies, the likes of the post and of
     * its comments, and its shares.
     *
     * @param string $postId The post's `_id`.
     * @param string $from   Earliest `created_at`, `datetime(3)` UTC.
     * @param string $to     Latest `created_at`.
     * @return list<array{dateHour: string, likesAdded: int, likesRemoved: int, sharesAdded: int, commentsAdded: int,
     *                    repliesAdded: int}>
     * @throws DatabaseError
     */
    public function post(string $postId, string $from, string $to): array
    {
        $wpdb = $this->db;
        $comments = $this->table(TableRegistry::COMMENTS);
        $likes = $this->table(TableRegistry::PROFILE_LIKES);
        $shares = $this->table(TableRegistry::PROFILE_SHARES);

        $commentRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, SUM(parent IS NULL) AS comments,
                SUM(parent IS NOT NULL) AS replies
                FROM %i WHERE post = %s AND created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $comments,
                $postId,
                $from,
                $to
            ),
            ARRAY_A
        );
        $postLikeRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, COUNT(*) AS likes
                FROM %i WHERE fk_id = %s AND fk_type = %s AND created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $likes,
                $postId,
                LikeRecord::TYPE_POST,
                $from,
                $to
            ),
            ARRAY_A
        );
        $commentLikeRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(l.created_at, %s) AS hour, COUNT(*) AS likes
                FROM %i AS c INNER JOIN %i AS l ON l.fk_id = c._id AND l.fk_type = %s
                WHERE c.post = %s AND l.created_at >= %s AND l.created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $comments,
                $likes,
                LikeRecord::TYPE_COMMENT,
                $postId,
                $from,
                $to
            ),
            ARRAY_A
        );
        $shareRows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT DATE_FORMAT(created_at, %s) AS hour, COUNT(*) AS shares
                FROM %i WHERE post_id = %s AND created_at >= %s AND created_at <= %s GROUP BY hour',
                self::HOUR_FORMAT,
                $shares,
                $postId,
                $from,
                $to
            ),
            ARRAY_A
        );

        return self::merge(
            $this->allRows($commentRows, $comments),
            [...$this->allRows($postLikeRows, $likes), ...$this->allRows($commentLikeRows, $likes)],
            $this->allRows($shareRows, $shares)
        );
    }

    /**
     * The hours of the three counts, each hour once, ascending.
     *
     * @param list<array<string, mixed>> $comments Rows `{hour, comments, replies}`.
     * @param list<array<string, mixed>> $likes    Rows `{hour, likes}`; an hour may come more than once.
     * @param list<array<string, mixed>> $shares   Rows `{hour, shares}`.
     * @return list<array{dateHour: string, likesAdded: int, likesRemoved: int, sharesAdded: int, commentsAdded: int,
     *                    repliesAdded: int}>
     */
    public static function merge(array $comments, array $likes, array $shares): array
    {
        $hours = [];
        $bucket = static function (string $hour) use (&$hours): void {
            $hours[$hour] ??= [
                'dateHour' => $hour,
                'likesAdded' => 0,
                'likesRemoved' => 0,
                'sharesAdded' => 0,
                'commentsAdded' => 0,
                'repliesAdded' => 0,
            ];
        };
        foreach ($comments as $row) {
            $hour = (string) $row['hour'];
            $bucket($hour);
            $hours[$hour]['commentsAdded'] += (int) $row['comments'];
            $hours[$hour]['repliesAdded'] += (int) $row['replies'];
        }
        foreach ($likes as $row) {
            $hour = (string) $row['hour'];
            $bucket($hour);
            $hours[$hour]['likesAdded'] += (int) $row['likes'];
        }
        foreach ($shares as $row) {
            $hour = (string) $row['hour'];
            $bucket($hour);
            $hours[$hour]['sharesAdded'] += (int) $row['shares'];
        }
        ksort($hours, SORT_STRING);

        return array_values($hours);
    }
}
// phpcs:enable
