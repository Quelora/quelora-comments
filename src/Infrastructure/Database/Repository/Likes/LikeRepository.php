<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Likes;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_profile_likes` and the like toggle of posts and comments (specs/data-model.md §6.1, §12.1).
 *
 * A like row and its two counters always change together: the liker's `profiles.likesCount` (the original's save
 * and document-delete hooks) and the target's `likesCount` (the original controllers' `$inc` / `incrementLikes`).
 * Keeping both in insert() and delete() means no caller can change one without the other.
 */
final class LikeRepository extends Repository
{
    /**
     * Target table of each `fk_type`.
     */
    private const TARGETS = [
        LikeRecord::TYPE_POST => TableRegistry::POSTS,
        LikeRecord::TYPE_COMMENT => TableRegistry::COMMENTS,
    ];

    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Counters          $counters    Counter updates.
     * @param Transaction       $transaction Transaction around each write and its counters.
     * @param Clock             $clock       Time source for stored dates.
     * @param ObjectIdGenerator $ids         Ids of rows created by toggle().
     */
    public function __construct(
        wpdb $db,
        TableRegistry $tables,
        private Counters $counters,
        private Transaction $transaction,
        private Clock $clock,
        private ObjectIdGenerator $ids
    ) {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a like: liker `likesCount` + 1 and target `likesCount` + 1.
     *
     * @throws DuplicateRow  On `PRIMARY`, or `profile_target` when the profile already likes the target.
     * @throws DatabaseError
     */
    public function insert(LikeRecord $like): void
    {
        $this->transaction->run(function () use ($like): void {
            $this->insertRow(TableRegistry::PROFILE_LIKES, [
                '_id' => $like->id,
                'profile_id' => $like->profileId,
                'fk_id' => $like->fkId,
                'fk_type' => $like->fkType,
                'created_at' => $like->createdAt,
            ]);
            $this->count($like, 1);
        });
    }

    /**
     * Removes a like: liker `likesCount` - 1 and target `likesCount` - 1 when the row existed.
     *
     * @return bool Whether the row existed.
     * @throws DatabaseError
     */
    public function delete(LikeRecord $like): bool
    {
        return $this->transaction->run(function () use ($like): bool {
            $deleted = $this->deleteById(TableRegistry::PROFILE_LIKES, $like->id);
            if ($deleted) {
                $this->count($like, -1);
            }

            return $deleted;
        });
    }

    /**
     * Likes the target, or removes the like when it exists (`likePost`, `likeComment`; §12.1, exact order).
     * The caller checks that the target exists and accepts likes.
     *
     * @throws DuplicateRow  When a concurrent request liked the same target first (the unique index decides).
     * @throws DatabaseError
     */
    public function toggle(string $profileId, string $fkType, string $fkId): LikeToggle
    {
        Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES);

        return $this->transaction->run(function () use ($profileId, $fkType, $fkId): LikeToggle {
            $existing = $this->find($profileId, $fkType, $fkId, true);
            if (null !== $existing) {
                $this->delete($existing);
                $liked = false;
                $likeId = $existing->id;
            } else {
                $likeId = $this->ids->generate();
                $this->insert(new LikeRecord(
                    $likeId,
                    $profileId,
                    $fkId,
                    $fkType,
                    SqlDateTime::fromMilliseconds($this->clock->milliseconds())
                ));
                $liked = true;
            }

            return new LikeToggle(
                $liked,
                $this->counters->value(self::TARGETS[$fkType], 'likesCount', $fkId),
                $likeId
            );
        });
    }

    /**
     * The like of a profile on a target, if any.
     *
     * @param bool $forUpdate Lock the row (or the gap where it would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function find(string $profileId, string $fkType, string $fkId, bool $forUpdate = false): ?LikeRecord
    {
        $table = $this->table(TableRegistry::PROFILE_LIKES);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND fk_type = %s AND fk_id = %s FOR UPDATE',
                    $table,
                    Guard::objectId($profileId),
                    Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES),
                    Guard::objectId($fkId)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND fk_type = %s AND fk_id = %s',
                    $table,
                    Guard::objectId($profileId),
                    Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES),
                    Guard::objectId($fkId)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : LikeRecord::fromRow($row);
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?LikeRecord
    {
        $table = $this->table(TableRegistry::PROFILE_LIKES);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : LikeRecord::fromRow($row);
    }

    /**
     * Which of the given targets the profile likes (the widget's batch "do I like these" query).
     *
     * @param list<string> $fkIds Target ids; queried in chunks of MAX_PAGE.
     * @return list<string> The liked ones, in no particular order.
     * @throws DatabaseError
     */
    public function likedTargetIds(string $profileId, string $fkType, array $fkIds): array
    {
        $table = $this->table(TableRegistry::PROFILE_LIKES);
        $liked = [];
        foreach (array_chunk(array_values(array_unique($fkIds)), self::MAX_PAGE) as $chunk) {
            $ids = array_map([Guard::class, 'objectId'], $chunk);
            $wpdb = $this->db;
            $found = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT fk_id FROM %i WHERE profile_id = %s AND fk_type = %s AND fk_id IN ('
                    . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                    array_merge(
                        [$table, Guard::objectId($profileId), Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES)],
                        $ids
                    )
                )
            );
            $this->failOn(true, $table, 'read from');
            foreach ($found as $id) {
                $liked[] = (string) $id;
            }
        }

        return $liked;
    }

    /**
     * A page of a profile's likes, newest first, after `$lastId` (§4.4, `getMore*`).
     *
     * @return list<LikeRecord>
     * @throws DatabaseError
     */
    public function pageByProfile(string $profileId, ?string $lastId, int $limit): array
    {
        $rows = $this->pageByOwner(TableRegistry::PROFILE_LIKES, 'profile_id', $profileId, $lastId, $limit);

        return array_map(static fn (array $row): LikeRecord => LikeRecord::fromRow($row), $rows);
    }

    /**
     * A page of the likes of one target, newest first, after `$lastId` (who liked a post or a comment).
     *
     * @return list<LikeRecord>
     * @throws DatabaseError
     */
    public function pageByTarget(string $fkType, string $fkId, ?string $lastId, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_LIKES);
        $wpdb = $this->db;
        if (null === $lastId) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE fk_id = %s AND fk_type = %s ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($fkId),
                    Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES),
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE fk_id = %s AND fk_type = %s
                    AND created_at < (SELECT l.created_at FROM %i AS l WHERE l._id = %s)
                    ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    Guard::objectId($fkId),
                    Guard::oneOf('fk_type', $fkType, LikeRecord::TYPES),
                    $table,
                    Guard::objectId($lastId),
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return array_map(
            static fn (array $row): LikeRecord => LikeRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * A page of a profile's likes whose liked post (title, description, type) or comment (text) contains
     * `$contains` (ignoring case and accents, sent hex-encoded: SearchText), newest first, after `$lastId`: the
     * `type=likes` search of a profile (specs/public-api.md §6). An empty `$contains` matches every like.
     *
     * @return list<LikeRecord>
     * @throws DatabaseError
     */
    public function searchByProfile(string $profileId, ?string $lastId, string $contains, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_LIKES);
        $cursor = null === $lastId ? '' : Guard::objectId($lastId);
        $wpdb = $this->db;
        $pattern = SearchText::contains($wpdb, $contains);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.* FROM %i AS l
                LEFT JOIN %i AS p ON l.fk_type = 'post' AND p._id = l.fk_id
                LEFT JOIN %i AS c ON l.fk_type = 'comment' AND c._id = l.fk_id
                WHERE l.profile_id = %s
                AND (%s = '' OR l.created_at < (SELECT o.created_at FROM %i AS o WHERE o._id = %s))
                AND (%s = '' OR p.title LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.description LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.type LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR c.text LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY l.created_at DESC, l._id DESC LIMIT %d",
                $table,
                $this->table(TableRegistry::POSTS),
                $this->table(TableRegistry::COMMENTS),
                Guard::objectId($profileId),
                $cursor,
                $table,
                $cursor,
                $pattern,
                $pattern,
                $pattern,
                $pattern,
                $pattern,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): LikeRecord => LikeRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * Moves the liker's and the target's counters together.
     *
     * @throws DatabaseError
     */
    private function count(LikeRecord $like, int $delta): void
    {
        $this->counters->add(TableRegistry::PROFILES, 'likesCount', $like->profileId, $delta);
        $this->counters->add(self::TARGETS[$like->fkType], 'likesCount', $like->fkId, $delta);
    }
}
// phpcs:enable
