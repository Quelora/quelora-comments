<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Follows;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; caching is the domain layer's choice.

/**
 * `quelora_profile_followers` and `quelora_profile_follow_requests` (specs/data-model.md §14, decision D89): who
 * follows whom, the requests still waiting for an answer, and the lists built from them.
 *
 * Every follow row is written together with both counters, in one transaction: the follower's `followingCount` and
 * the followed profile's `followersCount` go up when the row is stored and down when it is deleted, whoever deletes
 * it (unfollow, block, erasure). The original decremented only one side (§17), so its counters drifted; here
 * `followersCount` is always the number of rows with that `profile_id`, and `followingCount` the number with that
 * `follower_id`.
 *
 * Text searched in the lists is sent hex-encoded (SearchText): names may hold accents. The comparison uses
 * `utf8mb4_general_ci`, explicitly, so it ignores case and accents whatever the table's collation.
 */
final class FollowRepository extends Repository
{
    /**
     * Largest number of pending requests read for a profile: the list is not paginated, yet every query keeps a
     * hard limit.
     */
    public const MAX_REQUESTS = 100;

    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Counters          $counters    Counter updates.
     * @param Transaction       $transaction Transaction around each write and its counters.
     * @param Clock             $clock       Time source for stored dates.
     * @param ObjectIdGenerator $ids         Ids of new rows.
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
     * `followerId` starts following `profileId`: the row and both counters.
     *
     * @return FollowRecord|null The new row; null when the follow already existed.
     * @throws DuplicateRow  When a concurrent request stored the same follow first.
     * @throws DatabaseError
     */
    public function follow(string $followerId, string $profileId): ?FollowRecord
    {
        return $this->transaction->run(function () use ($followerId, $profileId): ?FollowRecord {
            if (null !== $this->find($followerId, $profileId, true)) {
                return null;
            }
            $follow = new FollowRecord($this->ids->generate(), $profileId, $followerId, $this->now());
            $this->insertRow(TableRegistry::PROFILE_FOLLOWERS, [
                '_id' => $follow->id,
                'profile_id' => $follow->profileId,
                'follower_id' => $follow->followerId,
                'created_at' => $follow->createdAt,
            ]);
            $this->counters->add(TableRegistry::PROFILES, 'followingCount', $followerId, 1);
            $this->counters->add(TableRegistry::PROFILES, 'followersCount', $profileId, 1);

            return $follow;
        });
    }

    /**
     * `followerId` stops following `profileId`: the row goes and both counters go down.
     *
     * @return bool Whether the follow existed.
     * @throws DatabaseError
     */
    public function unfollow(string $followerId, string $profileId): bool
    {
        return $this->transaction->run(function () use ($followerId, $profileId): bool {
            $follow = $this->find($followerId, $profileId, true);
            if (null === $follow || !$this->deleteById(TableRegistry::PROFILE_FOLLOWERS, $follow->id)) {
                return false;
            }
            $this->counters->add(TableRegistry::PROFILES, 'followingCount', $followerId, -1);
            $this->counters->add(TableRegistry::PROFILES, 'followersCount', $profileId, -1);

            return true;
        });
    }

    /**
     * The follow of `profileId` by `followerId`, if any.
     *
     * @param bool $forUpdate Lock the row (or the gap where it would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function find(string $followerId, string $profileId, bool $forUpdate = false): ?FollowRecord
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND follower_id = %s FOR UPDATE',
                    $table,
                    Guard::objectId($profileId),
                    Guard::objectId($followerId)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND follower_id = %s',
                    $table,
                    Guard::objectId($profileId),
                    Guard::objectId($followerId)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : FollowRecord::fromRow($row);
    }

    /**
     * The pending request of `requesterId` to `targetId`, if any (the oldest, should there be more than one).
     *
     * @param bool $forUpdate Lock the rows (or the gap where they would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function pendingRequest(string $requesterId, string $targetId, bool $forUpdate = false): ?FollowRequestRecord
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM %i WHERE profile_id = %s AND target_id = %s AND status = 'pending'
                    ORDER BY _id ASC LIMIT 1 FOR UPDATE",
                    $table,
                    Guard::objectId($requesterId),
                    Guard::objectId($targetId)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM %i WHERE profile_id = %s AND target_id = %s AND status = 'pending'
                    ORDER BY _id ASC LIMIT 1",
                    $table,
                    Guard::objectId($requesterId),
                    Guard::objectId($targetId)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : FollowRequestRecord::fromRow($row);
    }

    /**
     * Stores a pending request of `requesterId` to follow `targetId`, unless one is already waiting.
     *
     * @return FollowRequestRecord|null The new request; null when one was pending.
     * @throws DatabaseError
     */
    public function request(string $requesterId, string $targetId): ?FollowRequestRecord
    {
        return $this->transaction->run(function () use ($requesterId, $targetId): ?FollowRequestRecord {
            if (null !== $this->pendingRequest($requesterId, $targetId, true)) {
                return null;
            }
            $request = new FollowRequestRecord(
                $this->ids->generate(),
                $requesterId,
                $targetId,
                FollowRequestRecord::PENDING,
                $this->now()
            );
            $this->insertRow(TableRegistry::PROFILE_FOLLOW_REQUESTS, [
                '_id' => $request->id,
                'profile_id' => $request->profileId,
                'target_id' => $request->targetId,
                'status' => $request->status,
                'created_at' => $request->createdAt,
            ]);

            return $request;
        });
    }

    /**
     * Deletes the pending requests of `requesterId` to `targetId` (`cancelFollowRequest`).
     *
     * @return bool Whether one was pending.
     * @throws DatabaseError
     */
    public function cancelRequest(string $requesterId, string $targetId): bool
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM %i WHERE profile_id = %s AND target_id = %s AND status = 'pending'",
                $table,
                Guard::objectId($requesterId),
                Guard::objectId($targetId)
            )
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted > 0;
    }

    /**
     * The target's answer to the pending request of `requesterId` (`approveFollowRequest`): the request is marked
     * approved or rejected with `responded_at`, and an approval stores the follow with its counters, unless the
     * requester already follows the target.
     *
     * @return FollowRequestRecord|null The answered request; null when none was pending.
     * @throws DuplicateRow  When a concurrent request stored the same follow first.
     * @throws DatabaseError
     */
    public function answer(string $requesterId, string $targetId, bool $approve): ?FollowRequestRecord
    {
        return $this->transaction->run(function () use ($requesterId, $targetId, $approve): ?FollowRequestRecord {
            $pending = $this->pendingRequest($requesterId, $targetId, true);
            if (null === $pending) {
                return null;
            }
            $status = $approve ? FollowRequestRecord::APPROVED : FollowRequestRecord::REJECTED;
            $now = $this->now();
            $table = $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS);
            $wpdb = $this->db;
            // Every pending duplicate gets the same answer, so none is left waiting.
            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE %i SET status = %s, responded_at = %s
                    WHERE profile_id = %s AND target_id = %s AND status = 'pending'",
                    $table,
                    $status,
                    $now,
                    $pending->profileId,
                    $pending->targetId
                )
            );
            $this->failOn($updated, $table, 'update');
            if ($approve) {
                $this->follow($requesterId, $targetId);
            }

            return new FollowRequestRecord(
                $pending->id,
                $pending->profileId,
                $pending->targetId,
                $status,
                $pending->createdAt,
                $now
            );
        });
    }

    /**
     * Ends every tie between two members, both ways: the follows (with their counters) and the pending requests.
     * Blocking does it (decision D89).
     *
     * @return bool Whether anything was removed.
     * @throws DatabaseError
     */
    public function removeBetween(string $oneId, string $otherId): bool
    {
        return $this->transaction->run(function () use ($oneId, $otherId): bool {
            $removed = $this->unfollow($oneId, $otherId);
            $removed = $this->unfollow($otherId, $oneId) || $removed;
            $removed = $this->cancelRequest($oneId, $otherId) || $removed;

            return $this->cancelRequest($otherId, $oneId) || $removed;
        });
    }

    /**
     * Deletes one follow row, by its record, with both counters (the erasure of a member).
     *
     * @throws DatabaseError
     */
    public function delete(FollowRecord $follow): bool
    {
        return $this->unfollow($follow->followerId, $follow->profileId);
    }

    /**
     * Deletes one request row, whatever its status (the erasure of a member).
     *
     * @throws DatabaseError
     */
    public function deleteRequest(FollowRequestRecord $request): bool
    {
        return $this->deleteById(TableRegistry::PROFILE_FOLLOW_REQUESTS, $request->id);
    }

    /**
     * The viewer's relations with some profiles, in one statement: whom the viewer follows, who follows the viewer
     * and to whom the viewer has a pending request. Profiles without any relation are left out.
     *
     * @param list<string> $profileIds
     * @return array<string, array{following: bool, follower: bool, requested: bool}>
     * @throws DatabaseError
     */
    public function relations(string $viewerId, array $profileIds): array
    {
        $ids = array_values(array_unique(array_map([Guard::class, 'objectId'], $profileIds)));
        if ([] === $ids) {
            return [];
        }
        $viewer = Guard::objectId($viewerId);
        $followers = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $relations = [];
        foreach (array_chunk($ids, self::MAX_PAGE) as $chunk) {
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT 'following' AS kind, profile_id AS id FROM %i WHERE follower_id = %s AND profile_id IN ("
                    . implode(', ', array_fill(0, count($chunk), '%s'))
                    . ") UNION ALL SELECT 'follower', follower_id FROM %i WHERE profile_id = %s AND follower_id IN ("
                    . implode(', ', array_fill(0, count($chunk), '%s'))
                    . ") UNION ALL SELECT 'requested', target_id FROM %i WHERE profile_id = %s AND status = 'pending'"
                    . ' AND target_id IN ('
                    . implode(', ', array_fill(0, count($chunk), '%s'))
                    . ')',
                    array_merge(
                        [$followers, $viewer],
                        $chunk,
                        [$followers, $viewer],
                        $chunk,
                        [$this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS), $viewer],
                        $chunk
                    )
                ),
                ARRAY_A
            );
            foreach ($this->allRows($rows, $followers) as $row) {
                $id = (string) $row['id'];
                $relations[$id] ??= ['following' => false, 'follower' => false, 'requested' => false];
                $kind = (string) $row['kind'];
                if (isset($relations[$id][$kind])) {
                    $relations[$id][$kind] = true;
                }
            }
        }

        return $relations;
    }

    /**
     * What a profile shows of its follows, in one statement: its first followers and the first profiles it follows,
     * newest relation first, as the first page of pageOf() (the original's unsorted lists started with the oldest
     * relations, so the widget's "load more", which continues after the last item by relation, never reached the
     * rest), and the pending requests to it, oldest first (at most MAX_REQUESTS).
     *
     * @return array{followers: list<FollowEntry>, following: list<FollowEntry>, requests: list<FollowEntry>}
     * @throws DatabaseError
     */
    public function firstOf(string $profileId, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $profiles = $this->table(TableRegistry::PROFILES);
        $id = Guard::objectId($profileId);
        $limit = self::limit($limit);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "(SELECT p.*, f._id AS rel_id, f.created_at AS rel_created_at, 'followers' AS rel_side
                    FROM %i AS f INNER JOIN %i AS p ON p._id = f.follower_id
                    WHERE f.profile_id = %s ORDER BY f._id DESC LIMIT %d)
                UNION ALL
                (SELECT p.*, f._id, f.created_at, 'following'
                    FROM %i AS f INNER JOIN %i AS p ON p._id = f.profile_id
                    WHERE f.follower_id = %s ORDER BY f._id DESC LIMIT %d)
                UNION ALL
                (SELECT p.*, r._id, r.created_at, 'requests'
                    FROM %i AS r INNER JOIN %i AS p ON p._id = r.profile_id
                    WHERE r.target_id = %s AND r.status = 'pending' ORDER BY r._id ASC LIMIT %d)",
                $table,
                $profiles,
                $id,
                $limit,
                $table,
                $profiles,
                $id,
                $limit,
                $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS),
                $profiles,
                $id,
                self::MAX_REQUESTS
            ),
            ARRAY_A
        );
        $lists = ['followers' => [], 'following' => [], 'requests' => []];
        foreach ($this->allRows($rows, $table) as $row) {
            $side = (string) $row['rel_side'];
            if (isset($lists[$side])) {
                $lists[$side] = array_merge($lists[$side], self::entries([$row]));
            }
        }
        // A UNION does not promise the order of its parts' rows.
        $newest = static fn (FollowEntry $a, FollowEntry $b): int => strcmp($b->relId, $a->relId);
        usort($lists['followers'], $newest);
        usort($lists['following'], $newest);
        usort($lists['requests'], static fn (FollowEntry $a, FollowEntry $b): int => strcmp($a->relId, $b->relId));

        return $lists;
    }

    /**
     * A page of a profile's followers or of the profiles it follows, newest relation first, after the relation
     * `$lastId`, the other member's handle or names containing `$query` (any text when empty).
     *
     * `$lastId` is a relation id (`rel_id`, the `last_id` of the previous page) or the profile id of a member in the
     * list: the widget's first "load more" sends the `_id` of the last item of the profile's list (`_id` before
     * `rel_id`), so a member of the list stands for their relation with the owner. Both are ObjectIds of different
     * rows, so they never collide.
     *
     * @param string $side 'followers' or 'following'.
     * @return list<FollowEntry>
     * @throws DatabaseError
     */
    public function pageOf(string $profileId, string $side, ?string $lastId, string $query, int $limit): array
    {
        [$own, $other] = self::columns($side);
        $table = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $pattern = SearchText::contains($this->db, $query);
        $owner = Guard::objectId($profileId);
        $cursor = Guard::nullableObjectId($lastId) ?? '';
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.*, f._id AS rel_id, f.created_at AS rel_created_at
                FROM %i AS f INNER JOIN %i AS p ON p._id = f.%i
                WHERE f.%i = %s AND (%s = '' OR f._id < COALESCE(
                    (SELECT c._id FROM %i AS c WHERE c.%i = %s AND c.%i = %s),
                    %s
                ))
                AND (%s = '' OR p.name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.given_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.family_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY f._id DESC LIMIT %d",
                $table,
                $this->table(TableRegistry::PROFILES),
                $other,
                $own,
                $owner,
                $cursor,
                $table,
                $own,
                $owner,
                $other,
                $cursor,
                $cursor,
                $pattern,
                $pattern,
                $pattern,
                $pattern,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return self::entries($this->allRows($rows, $table));
    }

    /**
     * A page of the viewer's mutual follows (`getMutuals`): profiles the viewer follows that follow the viewer back,
     * newest follow first, after the relation `$lastId`, with the handle or names containing `$query`.
     *
     * @return list<FollowEntry> `relId` is the viewer's follow of the other member.
     * @throws DatabaseError
     */
    public function mutuals(string $viewerId, ?string $lastId, string $query, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $pattern = SearchText::contains($this->db, $query);
        $viewer = Guard::objectId($viewerId);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.*, f._id AS rel_id, f.created_at AS rel_created_at
                FROM %i AS f INNER JOIN %i AS p ON p._id = f.profile_id
                WHERE f.follower_id = %s
                AND EXISTS (SELECT 1 FROM %i AS b WHERE b.profile_id = %s AND b.follower_id = f.profile_id)
                AND (%s = '' OR f._id < %s)
                AND (%s = '' OR p.name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.given_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.family_name LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY f._id DESC LIMIT %d",
                $table,
                $this->table(TableRegistry::PROFILES),
                $viewer,
                $table,
                $viewer,
                Guard::nullableObjectId($lastId) ?? '',
                Guard::nullableObjectId($lastId) ?? '',
                $pattern,
                $pattern,
                $pattern,
                $pattern,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return self::entries($this->allRows($rows, $table));
    }

    /**
     * The columns of a side: the owner's column, then the other member's.
     *
     * @return array{string, string}
     */
    private static function columns(string $side): array
    {
        Guard::oneOf('side', $side, ['followers', 'following']);

        return 'followers' === $side ? ['profile_id', 'follower_id'] : ['follower_id', 'profile_id'];
    }

    /**
     * @param list<array<string, mixed>> $rows Profile rows with `rel_id` and `rel_created_at`.
     * @return list<FollowEntry>
     */
    private static function entries(array $rows): array
    {
        return array_map(
            static fn (array $row): FollowEntry => new FollowEntry(
                (string) $row['rel_id'],
                (string) $row['rel_created_at'],
                ProfileRecord::fromRow($row)
            ),
            $rows
        );
    }

    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }
}
// phpcs:enable
