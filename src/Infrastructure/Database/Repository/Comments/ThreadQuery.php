<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; the API layer caches the pages.

/**
 * The reads behind `/posts/{entity}/thread`, `/replies` and `/nested` (specs/public-api.md §4.1-§4.3): keyset pages
 * of shown comments in the four orders, and a comment's shown descendants.
 *
 * Shown means visible, or removed (deleted by its author or hidden by a moderator) while it still has visible
 * replies: such a comment stays in the tree as a placeholder so its replies remain reachable (decision D28;
 * CommentPresenter blanks it). A removed comment without replies is left out, as in the original. In the moderator's
 * view (specs/frontend-moderation.md §5.1) the comments a moderator hid and the pending ones are shown as well,
 * whatever their replies.
 *
 * The hot score of `smart` is computed in SQL at query time (decision D26, specs/services.md §11.3) as of a time
 * the caller fixes, and every row carries it as `rankingScore`: the stored `ranking_score` is never refreshed in
 * the port, nor read by any order or cursor. The score is `(1 + likes * 1.5 + replies * 2 + log10(trust + 1)) /
 * (hours + 2)^1.8`, with the baseline of 1 of decision D90 (HotScore), so comments without engagement decay with
 * age and read newest first. A `smart` cursor is the score of the cursor comment computed by the same expression
 * in the same statement, so the comparison is exact and consecutive pages at the same time never repeat or skip a
 * comment.
 */
final class ThreadQuery extends Repository
{
    /**
     * Levels of descendants under a nested root: `$graphLookup` with `maxDepth: 10` (specs/public-api.md §4.3).
     */
    public const NESTED_LEVELS = 11;

    /**
     * Largest tree `descendants()` returns. The original had no bound; a hard limit keeps the request bounded
     * (docs/conventions.md) and is far above what a reply chain under one comment holds.
     */
    public const NESTED_MAX = 1000;

    /**
     * Upper bound of `_id` for a first page sorted newest first: `~` sorts after every hex digit in ascii_bin.
     */
    private const AFTER_LAST_ID = '~';

    /**
     * A page of a post's shown top-level comments (`/thread`).
     *
     * @param string      $asOf        Time of the hot score, `datetime(3)` UTC.
     * @param string|null $cursorId    `lastCommentId`: a valid id, or null for the first page.
     * @param bool        $includeLast Include the cursor comment itself.
     * @param bool        $moderator   The moderator's view (specs/frontend-moderation.md §5.1): hidden and pending
     *                                 comments are shown too.
     * @return list<CommentRecord> `rankingScore` holds the hot score.
     * @throws DatabaseError
     */
    public function topLevel(
        string $postId,
        string $sort,
        ?string $cursorId,
        bool $includeLast,
        int $limit,
        string $asOf,
        bool $moderator = false
    ): array {
        return $this->page('post', $postId, true, $sort, $cursorId, [$includeLast, $moderator], $limit, $asOf);
    }

    /**
     * A page of a comment's shown direct replies (`/replies`).
     *
     * @param string      $asOf        Time of the hot score, `datetime(3)` UTC.
     * @param string|null $cursorId    `lastCommentId`: a valid id, or null for the first page.
     * @param bool        $includeLast Include the cursor comment itself.
     * @param bool        $moderator   The moderator's view: hidden and pending comments are shown too.
     * @return list<CommentRecord> `rankingScore` holds the hot score.
     * @throws DatabaseError
     */
    public function replies(
        string $parentId,
        string $sort,
        ?string $cursorId,
        bool $includeLast,
        int $limit,
        string $asOf,
        bool $moderator = false
    ): array {
        return $this->page('parent', $parentId, false, $sort, $cursorId, [$includeLast, $moderator], $limit, $asOf);
    }

    /**
     * The shown descendants of a comment down to NESTED_LEVELS levels, level by level. The original's
     * `restrictSearchWithMatch: {visible: true}` cut the branch under a hidden comment; a placeholder keeps it
     * (decision D28). At most NESTED_MAX rows, unordered.
     *
     * @param string $asOf      Time of the hot score, `datetime(3)` UTC.
     * @param bool   $moderator The moderator's view: hidden and pending comments are shown too.
     * @return list<CommentRecord> `rankingScore` holds the hot score.
     * @throws DatabaseError
     */
    public function descendants(string $rootId, string $asOf, bool $moderator = false): array
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $found = [];
        $parents = [Guard::objectId($rootId)];
        for ($level = 0; $level < self::NESTED_LEVELS && [] !== $parents; ++$level) {
            $children = [];
            foreach (array_chunk($parents, self::MAX_PAGE) as $chunk) {
                $room = self::NESTED_MAX - count($found) - count($children);
                if ($room <= 0) {
                    break;
                }
                $wpdb = $this->db;
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        'SELECT c.*, (1 + c.likesCount * 1.5 + c.repliesCount * 2
                            + LOG10(GREATEST(c.trust_snapshot_initial_score, 0) + 1))
                            / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, c.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS hot
                        FROM %i c WHERE (c.visible = 1 OR c.repliesCount > 0 OR (%d = 1 AND c.hidden_by IN (%s, %s)))
                        AND c.parent IN ('
                        . implode(', ', array_fill(0, count($chunk), '%s'))
                        . ') ORDER BY c._id LIMIT %d',
                        array_merge([$asOf, $table], self::moderated($moderator), $chunk, [$room])
                    ),
                    ARRAY_A
                );
                array_push($children, ...self::records($this->allRows($rows, $table)));
            }
            array_push($found, ...$children);
            $parents = array_map(static fn (CommentRecord $child): string => $child->id, $children);
        }

        return $found;
    }

    /**
     * One keyset page in the given order (`getEntityThread` and `getEntityReplies`, steps 3-6).
     *
     * @param string $scope    `post` (with `$topLevel`) or `parent`: the column the list is filtered on.
     * @param bool   $topLevel Only comments without a parent.
     * @param array{bool, bool} $flags Include the cursor comment itself; the moderator's view.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    private function page(
        string $scope,
        string $scopeId,
        bool $topLevel,
        string $sort,
        ?string $cursorId,
        array $flags,
        int $limit,
        string $asOf
    ): array {
        [$includeLast, $moderator] = $flags;
        $scopeId = Guard::objectId($scopeId);
        $limit = self::limit($limit);
        if (!ThreadSort::byScore($sort)) {
            $order = [ThreadSort::NEWEST === $sort, $moderator];

            return $this->byCreation($scope, $scopeId, $topLevel, $order, $cursorId, $includeLast, $limit, $asOf);
        }
        // A score cursor needs the cursor comment (any post, any visibility); without it the first page is returned.
        if (null !== $cursorId && !$this->exists($cursorId)) {
            $cursorId = null;
        }
        [$column, $cursorColumn] = ThreadSort::SMART === $sort ? ['hot', 'cursor_hot'] : ['likesCount', 'cursor_likes'];

        if (null === $cursorId) {
            return $this->byScore($scope, $scopeId, $topLevel, [$column, $moderator], $limit, $asOf);
        }
        $cursor = [$cursorColumn, $cursorId, $includeLast];

        return $this->byScoreAfter($scope, $scopeId, $topLevel, [$column, $moderator], $cursor, $limit, $asOf);
    }

    /**
     * `newest` and `oldest`: ordered by `created_at` and `_id`, and the cursor compares the same pair: the cursor
     * comment's creation date, then `_id`. The original compared `_id` only, which matched its order because a MongoDB
     * process issues ObjectIds in creation order; the port's ids are not ordered within one second (each request
     * draws its own random part), so comparing `_id` alone skipped or repeated comments written in the same second.
     * A cursor id that names no comment (and the first page's bounds) falls back to the `_id` comparison.
     *
     * @param array{bool, bool} $order Newest first; the moderator's view.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    private function byCreation(
        string $scope,
        string $scopeId,
        bool $topLevel,
        array $order,
        ?string $cursorId,
        bool $includeLast,
        int $limit,
        string $asOf
    ): array {
        [$newestFirst, $moderator] = $order;
        [$shown, $hidden, $pending] = self::moderated($moderator);
        $table = $this->table(TableRegistry::COMMENTS);
        $cursor = null === $cursorId ? ($newestFirst ? self::AFTER_LAST_ID : '') : Guard::objectId($cursorId);
        $inclusive = null !== $cursorId && $includeLast ? 1 : 0;
        $wpdb = $this->db;
        if ($newestFirst) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT c.*, (1 + c.likesCount * 1.5 + c.repliesCount * 2
                        + LOG10(GREATEST(c.trust_snapshot_initial_score, 0) + 1))
                        / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, c.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS hot
                    FROM %i c LEFT JOIN (SELECT k.created_at AS cursor_at FROM %i k WHERE k._id = %s) cur ON 1 = 1
                    WHERE c.%i = %s AND (%d = 0 OR c.parent IS NULL)
                    AND (c.visible = 1 OR c.repliesCount > 0 OR (%d = 1 AND c.hidden_by IN (%s, %s)))
                    AND ((%d = 1 AND c._id = %s)
                        OR (cur.cursor_at IS NULL AND c._id < %s)
                        OR c.created_at < cur.cursor_at
                        OR (c.created_at = cur.cursor_at AND c._id < %s))
                    ORDER BY c.created_at DESC, c._id DESC LIMIT %d',
                    [
                        $asOf, $table, $table, $cursor, $scope, $scopeId, $topLevel ? 1 : 0, $shown, $hidden,
                        $pending, $inclusive, $cursor, $cursor, $cursor, $limit,
                    ]
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT c.*, (1 + c.likesCount * 1.5 + c.repliesCount * 2
                        + LOG10(GREATEST(c.trust_snapshot_initial_score, 0) + 1))
                        / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, c.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS hot
                    FROM %i c LEFT JOIN (SELECT k.created_at AS cursor_at FROM %i k WHERE k._id = %s) cur ON 1 = 1
                    WHERE c.%i = %s AND (%d = 0 OR c.parent IS NULL)
                    AND (c.visible = 1 OR c.repliesCount > 0 OR (%d = 1 AND c.hidden_by IN (%s, %s)))
                    AND ((%d = 1 AND c._id = %s)
                        OR (cur.cursor_at IS NULL AND c._id > %s)
                        OR c.created_at > cur.cursor_at
                        OR (c.created_at = cur.cursor_at AND c._id > %s))
                    ORDER BY c.created_at ASC, c._id ASC LIMIT %d',
                    [
                        $asOf, $table, $table, $cursor, $scope, $scopeId, $topLevel ? 1 : 0, $shown, $hidden,
                        $pending, $inclusive, $cursor, $cursor, $cursor, $limit,
                    ]
                ),
                ARRAY_A
            );
        }

        return self::records($this->allRows($rows, $table));
    }

    /**
     * First page of a score order (`hot` or `likesCount`, then `_id`, descending).
     *
     * @param array{string, bool} $score The column, `hot` or `likesCount` (never input); the moderator's view.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    private function byScore(
        string $scope,
        string $scopeId,
        bool $topLevel,
        array $score,
        int $limit,
        string $asOf
    ): array {
        [$column, $moderator] = $score;
        [$shown, $hidden, $pending] = self::moderated($moderator);
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT r.* FROM (
                    SELECT c.*, (1 + c.likesCount * 1.5 + c.repliesCount * 2
                        + LOG10(GREATEST(c.trust_snapshot_initial_score, 0) + 1))
                        / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, c.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS hot
                    FROM %i c WHERE c.%i = %s AND (%d = 0 OR c.parent IS NULL)
                    AND (c.visible = 1 OR c.repliesCount > 0 OR (%d = 1 AND c.hidden_by IN (%s, %s)))
                ) r ORDER BY r.%i DESC, r._id DESC LIMIT %d',
                [$asOf, $table, $scope, $scopeId, $topLevel ? 1 : 0, $shown, $hidden, $pending, $column, $limit]
            ),
            ARRAY_A
        );

        return self::records($this->allRows($rows, $table));
    }

    /**
     * A later page of a score order: `(score < v) OR (score = v AND _id < last)`, `_id <= last` with includeLast,
     * where `v` is the cursor comment's score computed in the same statement.
     *
     * @param array{string, bool}        $score  The column, `hot` or `likesCount` (never input); the moderator's
     *                                            view.
     * @param array{string, string, bool} $cursor The cursor row's column holding the same value (never input), the
     *                                            cursor id, and whether the cursor comment is included.
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    private function byScoreAfter(
        string $scope,
        string $scopeId,
        bool $topLevel,
        array $score,
        array $cursor,
        int $limit,
        string $asOf
    ): array {
        [$column, $moderator] = $score;
        [$shown, $hidden, $pending] = self::moderated($moderator);
        [$cursorColumn, $cursorId, $includeLast] = $cursor;
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT r.* FROM (
                    SELECT c.*, (1 + c.likesCount * 1.5 + c.repliesCount * 2
                        + LOG10(GREATEST(c.trust_snapshot_initial_score, 0) + 1))
                        / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, c.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS hot
                    FROM %i c WHERE c.%i = %s AND (%d = 0 OR c.parent IS NULL)
                    AND (c.visible = 1 OR c.repliesCount > 0 OR (%d = 1 AND c.hidden_by IN (%s, %s)))
                ) r
                JOIN (
                    SELECT k._id AS cursor_id, k.likesCount AS cursor_likes,
                        (1 + k.likesCount * 1.5 + k.repliesCount * 2
                        + LOG10(GREATEST(k.trust_snapshot_initial_score, 0) + 1))
                        / POW(GREATEST(TIMESTAMPDIFF(MICROSECOND, k.created_at, %s), 0) / 3.6E9 + 2, 1.8) AS cursor_hot
                    FROM %i k WHERE k._id = %s
                ) cur
                WHERE r.%i < cur.%i OR (r.%i = cur.%i AND (r._id < cur.cursor_id OR (%d = 1 AND r._id = cur.cursor_id)))
                ORDER BY r.%i DESC, r._id DESC LIMIT %d',
                [
                    $asOf, $table, $scope, $scopeId, $topLevel ? 1 : 0, $shown, $hidden, $pending,
                    $asOf, $table, Guard::objectId($cursorId),
                    $column, $cursorColumn, $column, $cursorColumn, $includeLast ? 1 : 0,
                    $column, $limit,
                ]
            ),
            ARRAY_A
        );

        return self::records($this->allRows($rows, $table));
    }

    /**
     * Whether a comment exists, whatever its post and visibility.
     *
     * @throws DatabaseError
     */
    private function exists(string $id): bool
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $found = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE _id = %s', $table, Guard::objectId($id)));
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * The values of the moderator clause of the "shown" filter: for a moderator (specs/frontend-moderation.md §5.1)
     * the comments a moderator hid and the pending ones are shown too.
     *
     * @return array{int, string, string}
     */
    private static function moderated(bool $moderator): array
    {
        return [$moderator ? 1 : 0, CommentRecord::HIDDEN_BY_MODERATOR, CommentRecord::HIDDEN_PENDING];
    }

    /**
     * Records whose `rankingScore` is the hot score computed by the query.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<CommentRecord>
     */
    private static function records(array $rows): array
    {
        return array_map(
            static function (array $row): CommentRecord {
                $row['ranking_score'] = $row['hot'];

                return CommentRecord::fromRow($row);
            },
            $rows
        );
    }
}
// phpcs:enable
