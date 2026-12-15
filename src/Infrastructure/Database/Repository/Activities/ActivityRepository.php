<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Activities;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_activities` (specs/data-model.md §8). The plugin inserts activities synchronously, in the transaction of
 * the event that causes them (the caller wraps both in one Transaction::run()).
 */
final class ActivityRepository extends Repository
{
    /**
     * Rows older than this are expired (the original TTL index, `expires: '30d'`), even before the purge job runs.
     */
    public const RETENTION_MS = 2_592_000_000;

    /**
     * Size of the feed the original returns.
     */
    public const FEED_SIZE = 50;

    /**
     * @param wpdb          $db     WordPress database access.
     * @param TableRegistry $tables Table names of the current site.
     * @param Clock         $clock  Time source for the expiry filter.
     */
    public function __construct(wpdb $db, TableRegistry $tables, private Clock $clock)
    {
        parent::__construct($db, $tables);
    }

    /**
     * @throws DuplicateRow  On `PRIMARY`.
     * @throws DatabaseError
     */
    public function insert(ActivityRecord $activity): void
    {
        $this->insertRow(TableRegistry::ACTIVITIES, [
            '_id' => $activity->id,
            'author' => $activity->author,
            'target_profile_id' => $activity->targetProfileId,
            'profile_id' => $activity->profileId,
            'author_username' => $activity->authorUsername,
            'picture' => $activity->picture,
            'action_type' => $activity->actionType,
            'target_type' => $activity->targetType,
            'target_id' => $activity->targetId,
            'target_preview' => $activity->targetPreview,
            'target_author' => $activity->targetAuthor,
            'created_at' => $activity->createdAt,
            'references_profileId' => $activity->referencesProfileId,
            'references_replyId' => $activity->referencesReplyId,
            'references_commentId' => $activity->referencesCommentId,
            'references_entity' => $activity->referencesEntity,
        ]);
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?ActivityRecord
    {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ActivityRecord::fromRow($row);
    }

    /**
     * Deletes up to `$limit` activities created before `$before` (`datetime(3)`, UTC); returns how many. The purge
     * job calls it in a loop (specs/data-model.md §13.1).
     *
     * @throws DatabaseError
     */
    public function deleteCreatedBefore(string $before, int $limit): int
    {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE created_at < %s LIMIT %d', $table, $before, max(1, $limit))
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * Deletes up to `$limit` activities that involve a profile, as the actor (`profile_id`, `author`) or as the
     * member they are about (`target_profile_id`, `target.author`); returns how many (personal-data erasure). Rows
     * carry the actor's handle and picture and a preview of the text they are about, and no counter depends on them.
     *
     * @throws DatabaseError
     */
    public function deleteInvolving(string $profileId, string $author, int $limit): int
    {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $wpdb = $this->db;
        $deleted = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE profile_id = %s OR target_profile_id = %s OR author = %s OR target_author = %s
                LIMIT %d',
                $table,
                Guard::objectId($profileId),
                $profileId,
                $author,
                $author,
                max(1, $limit)
            )
        );
        $this->failOn($deleted, $table, 'delete from');

        return (int) $deleted;
    }

    /**
     * Whether the actor addressed an activity of this type to the profile at or after `$since` (`datetime(3)`).
     *
     * @throws DatabaseError
     */
    public function sentSince(string $actorId, string $targetProfileId, string $actionType, string $since): bool
    {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $wpdb = $this->db;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE target_profile_id = %s AND action_type = %s AND profile_id = %s
                AND created_at >= %s LIMIT 1',
                $table,
                Guard::objectId($targetProfileId),
                Guard::oneOf('action_type', $actionType, ActivityRecord::ACTION_TYPES),
                Guard::objectId($actorId),
                $since
            )
        );
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * The newest unexpired activities of a profile's feed (`getActivities`): those addressed to the profile by
     * others (`target_profile_id = me AND profile_id != me`) and, with `$withFollowed`, the activity of the members
     * it follows (decision D89).
     *
     * A followed member's activity is what they did themselves and is about their own profile (`profile_id =
     * target_profile_id`: their comments, post likes and shares). The original also showed what others did to the
     * followed member (replies to them, likes of their comments, their new followers), which the widget labels
     * "replied to your comment" or "liked your comment" as if it were about the reader; those rows are left out. A
     * followed member who shows their activity to nobody (`onlyme`) contributes nothing.
     *
     * @param bool        $withFollowed Whether the followed members' activity is part of it (following is on).
     * @param string|null $after        Only rows created after this `datetime(3)` (the `since` parameter: newer items).
     * @param string|null $before       Only rows created before this `datetime(3)` (`lastActivityTime`: an older page).
     * @return list<ActivityRecord>
     * @throws DatabaseError
     */
    public function feed(
        string $profileId,
        bool $withFollowed = false,
        int $limit = self::FEED_SIZE,
        ?string $after = null,
        ?string $before = null
    ): array {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $expired = SqlDateTime::fromMilliseconds($this->clock->milliseconds() - self::RETENTION_MS);
        $limit = self::limit($limit);
        $wpdb = $this->db;
        if (!$withFollowed) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM %i WHERE target_profile_id = %s AND profile_id <> %s
                    AND created_at >= %s AND (%s = '' OR created_at > %s) AND (%s = '' OR created_at < %s)
                    ORDER BY created_at DESC, _id DESC LIMIT %d",
                    $table,
                    Guard::objectId($profileId),
                    $profileId,
                    $expired,
                    $after ?? '',
                    $after ?? SqlDateTime::EARLIEST,
                    $before ?? '',
                    $before ?? SqlDateTime::LATEST,
                    $limit
                ),
                ARRAY_A
            );
        } else {
            // Two indexed branches (target_created), each sorted and limited, merged and limited again.
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "(SELECT a.* FROM %i AS a WHERE a.target_profile_id = %s AND a.profile_id <> %s
                        AND a.created_at >= %s AND (%s = '' OR a.created_at > %s) AND (%s = '' OR a.created_at < %s)
                        ORDER BY a.created_at DESC, a._id DESC LIMIT %d)
                    UNION ALL
                    (SELECT a.* FROM %i AS f
                        INNER JOIN %i AS p ON p._id = f.profile_id AND p.settings_privacy_showActivity <> 'onlyme'
                        INNER JOIN %i AS a ON a.target_profile_id = f.profile_id AND a.profile_id = f.profile_id
                        WHERE f.follower_id = %s
                        AND a.created_at >= %s AND (%s = '' OR a.created_at > %s) AND (%s = '' OR a.created_at < %s)
                        ORDER BY a.created_at DESC, a._id DESC LIMIT %d)
                    ORDER BY created_at DESC, _id DESC LIMIT %d",
                    $table,
                    Guard::objectId($profileId),
                    $profileId,
                    $expired,
                    $after ?? '',
                    $after ?? SqlDateTime::EARLIEST,
                    $before ?? '',
                    $before ?? SqlDateTime::LATEST,
                    $limit,
                    $this->table(TableRegistry::PROFILE_FOLLOWERS),
                    $this->table(TableRegistry::PROFILES),
                    $table,
                    $profileId,
                    $expired,
                    $after ?? '',
                    $after ?? SqlDateTime::EARLIEST,
                    $before ?? '',
                    $before ?? SqlDateTime::LATEST,
                    $limit,
                    $limit
                ),
                ARRAY_A
            );
        }

        return array_map(
            static fn (array $row): ActivityRecord => ActivityRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }
}
// phpcs:enable
