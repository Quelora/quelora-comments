<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Privacy;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRequestRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportEntryRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; personal data is never cached.

/**
 * The rows that belong to one member, for the WordPress personal data exporter and eraser.
 *
 * Every list is in creation order (`created_at`, then `_id`) and read by offset, because the exporter is paged by
 * page number. The eraser reads the first rows again on every page: it removes or rewrites what it read, so the next
 * read starts with the rows still to do. Pages hold at most Repository::MAX_PAGE rows.
 */
final class PersonalDataQuery extends Repository
{
    /**
     * The member's comments and replies, whatever their visibility: an invisible comment still stores its text.
     *
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function comments(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): CommentRecord => CommentRecord::fromRow($row),
            $this->owned(TableRegistry::COMMENTS, 'profile_id', $profileId, $offset, $limit)
        );
    }

    /**
     * The member's comments whose content was not erased yet: those that still carry another `author` than the
     * erased one.
     *
     * @param string $erasedAuthor The `author` erased comments take (AuthorId::erased()).
     * @return list<CommentRecord>
     * @throws DatabaseError
     */
    public function commentsToErase(string $profileId, string $erasedAuthor, int $limit): array
    {
        $table = $this->table(TableRegistry::COMMENTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s AND author <> %s ORDER BY created_at ASC, _id ASC LIMIT %d',
                $table,
                Guard::objectId($profileId),
                $erasedAuthor,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): CommentRecord => CommentRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * Likes the member gave, on posts and comments.
     *
     * @return list<LikeRecord>
     * @throws DatabaseError
     */
    public function likes(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): LikeRecord => LikeRecord::fromRow($row),
            $this->owned(TableRegistry::PROFILE_LIKES, 'profile_id', $profileId, $offset, $limit)
        );
    }

    /**
     * @return list<BookmarkRecord>
     * @throws DatabaseError
     */
    public function bookmarks(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): BookmarkRecord => BookmarkRecord::fromRow($row),
            $this->owned(TableRegistry::PROFILE_BOOKMARKS, 'profile_id', $profileId, $offset, $limit)
        );
    }

    /**
     * @return list<ShareRecord>
     * @throws DatabaseError
     */
    public function shares(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): ShareRecord => ShareRecord::fromRow($row),
            $this->owned(TableRegistry::PROFILE_SHARES, 'profile_id', $profileId, $offset, $limit)
        );
    }

    /**
     * Blocks the member made.
     *
     * @return list<BlockRecord>
     * @throws DatabaseError
     */
    public function blocks(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): BlockRecord => BlockRecord::fromRow($row),
            $this->owned(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $profileId, $offset, $limit)
        );
    }

    /**
     * Blocks the member made and blocks of the member by others.
     *
     * @return list<BlockRecord>
     * @throws DatabaseError
     */
    public function blocksInvolving(string $profileId, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_BLOCKS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE blocker_id = %s OR blocked_id = %s ORDER BY created_at ASC, _id ASC LIMIT %d',
                $table,
                Guard::objectId($profileId),
                $profileId,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): BlockRecord => BlockRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The entries the member added to reports (the reports the member filed).
     *
     * @return list<ReportEntryRecord>
     * @throws DatabaseError
     */
    public function reportEntries(string $profileId, int $offset, int $limit): array
    {
        return array_map(
            static fn (array $row): ReportEntryRecord => ReportEntryRecord::fromRow($row),
            $this->owned(TableRegistry::REPORT_ENTRIES, 'profile_id', $profileId, $offset, $limit)
        );
    }

    /**
     * Notifications addressed to the member by others (activities whose target is the member), expired or not: a
     * stored row is personal data until the purge job removes it.
     *
     * @return list<ActivityRecord>
     * @throws DatabaseError
     */
    public function notifications(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::ACTIVITIES);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE target_profile_id = %s AND profile_id <> %s
                ORDER BY created_at ASC, _id ASC LIMIT %d OFFSET %d',
                $table,
                Guard::objectId($profileId),
                $profileId,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): ActivityRecord => ActivityRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The follows the member is part of, both ways: whom the member follows and who follows the member.
     *
     * @return list<FollowRecord>
     * @throws DatabaseError
     */
    public function follows(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOWERS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE follower_id = %s OR profile_id = %s
                ORDER BY created_at ASC, _id ASC LIMIT %d OFFSET %d',
                $table,
                Guard::objectId($profileId),
                $profileId,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): FollowRecord => FollowRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The follow requests the member sent or received, whatever their status.
     *
     * @return list<FollowRequestRecord>
     * @throws DatabaseError
     */
    public function followRequests(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::PROFILE_FOLLOW_REQUESTS);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s OR target_id = %s
                ORDER BY created_at ASC, _id ASC LIMIT %d OFFSET %d',
                $table,
                Guard::objectId($profileId),
                $profileId,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): FollowRequestRecord => FollowRequestRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * Rows of a table whose owner column holds the profile, in creation order.
     *
     * @param string $base   Base table name (a TableRegistry constant).
     * @param string $column Owner column, from this class only.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function owned(string $base, string $column, string $profileId, int $offset, int $limit): array
    {
        $table = $this->table($base);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE %i = %s ORDER BY created_at ASC, _id ASC LIMIT %d OFFSET %d',
                $table,
                $column,
                Guard::objectId($profileId),
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return $this->allRows($rows, $table);
    }
}
// phpcs:enable
