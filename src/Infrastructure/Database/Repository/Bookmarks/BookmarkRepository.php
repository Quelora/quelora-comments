<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Bookmarks;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Counters;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_profile_bookmarks` and the bookmark toggle (specs/data-model.md §6.2, §12.1). Every insert and delete
 * moves the owner's `profiles.bookmarksCount`, as the original's save and document-delete hooks do.
 */
final class BookmarkRepository extends Repository
{
    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Counters          $counters    Counter updates.
     * @param Transaction       $transaction Transaction around each write and its counter.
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
     * Stores a bookmark: owner `bookmarksCount` + 1.
     *
     * @throws DuplicateRow  On `PRIMARY`, or `profile_post` when the post is already bookmarked.
     * @throws DatabaseError
     */
    public function insert(BookmarkRecord $bookmark): void
    {
        $this->transaction->run(function () use ($bookmark): void {
            $this->insertRow(TableRegistry::PROFILE_BOOKMARKS, [
                '_id' => $bookmark->id,
                'profile_id' => $bookmark->profileId,
                'post_id' => $bookmark->postId,
                'created_at' => $bookmark->createdAt,
            ]);
            $this->counters->add(TableRegistry::PROFILES, 'bookmarksCount', $bookmark->profileId, 1);
        });
    }

    /**
     * Removes a bookmark: owner `bookmarksCount` - 1 when the row existed.
     *
     * @throws DatabaseError
     */
    public function delete(BookmarkRecord $bookmark): bool
    {
        return $this->transaction->run(function () use ($bookmark): bool {
            $deleted = $this->deleteById(TableRegistry::PROFILE_BOOKMARKS, $bookmark->id);
            if ($deleted) {
                $this->counters->add(TableRegistry::PROFILES, 'bookmarksCount', $bookmark->profileId, -1);
            }

            return $deleted;
        });
    }

    /**
     * Bookmarks the post, or removes the bookmark when it exists. The caller resolves the post and the profile.
     *
     * @return bool Whether the post is bookmarked now.
     * @throws DuplicateRow  When a concurrent request bookmarked the post first.
     * @throws DatabaseError
     */
    public function toggle(string $profileId, string $postId): bool
    {
        return $this->transaction->run(function () use ($profileId, $postId): bool {
            $existing = $this->find($profileId, $postId, true);
            if (null !== $existing) {
                $this->delete($existing);

                return false;
            }
            $this->insert(new BookmarkRecord(
                $this->ids->generate(),
                $profileId,
                $postId,
                SqlDateTime::fromMilliseconds($this->clock->milliseconds())
            ));

            return true;
        });
    }

    /**
     * The bookmark of a profile on a post, if any.
     *
     * @param bool $forUpdate Lock the row (or the gap where it would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function find(string $profileId, string $postId, bool $forUpdate = false): ?BookmarkRecord
    {
        $table = $this->table(TableRegistry::PROFILE_BOOKMARKS);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND post_id = %s FOR UPDATE',
                    $table,
                    Guard::objectId($profileId),
                    Guard::objectId($postId)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE profile_id = %s AND post_id = %s',
                    $table,
                    Guard::objectId($profileId),
                    Guard::objectId($postId)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : BookmarkRecord::fromRow($row);
    }

    /**
     * Which of the given posts the profile bookmarked (`authorBookmarked` of `/posts/stats`).
     *
     * @param list<string> $postIds At most MAX_PAGE posts.
     * @return list<string> The bookmarked ones, in no particular order.
     * @throws DatabaseError
     */
    public function bookmarkedPostIds(string $profileId, array $postIds): array
    {
        if ([] === $postIds) {
            return [];
        }
        $postIds = array_map([Guard::class, 'objectId'], array_slice($postIds, 0, self::MAX_PAGE));
        $table = $this->table(TableRegistry::PROFILE_BOOKMARKS);
        $wpdb = $this->db;
        $found = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT post_id FROM %i WHERE profile_id = %s AND post_id IN ('
                . implode(', ', array_fill(0, count($postIds), '%s')) . ')',
                array_merge([$table, Guard::objectId($profileId)], $postIds)
            )
        );
        $this->failOn(true, $table, 'read from');

        return array_map('strval', $found);
    }

    /**
     * A page of a profile's bookmarks, newest first, after `$lastId` (§4.4, `getMore*`).
     *
     * @return list<BookmarkRecord>
     * @throws DatabaseError
     */
    public function pageByProfile(string $profileId, ?string $lastId, int $limit): array
    {
        $rows = $this->pageByOwner(TableRegistry::PROFILE_BOOKMARKS, 'profile_id', $profileId, $lastId, $limit);

        return array_map(static fn (array $row): BookmarkRecord => BookmarkRecord::fromRow($row), $rows);
    }

    /**
     * A page of a profile's bookmarks of posts matching `$contains`, newest first, after `$lastId` (the
     * `type=bookmarks` search of a profile).
     *
     * @return list<BookmarkRecord>
     * @throws DatabaseError
     */
    public function searchByProfile(string $profileId, ?string $lastId, string $contains, int $limit): array
    {
        $rows = $this->searchPostsOfOwner(TableRegistry::PROFILE_BOOKMARKS, $profileId, $lastId, $contains, $limit);

        return array_map(static fn (array $row): BookmarkRecord => BookmarkRecord::fromRow($row), $rows);
    }
}
// phpcs:enable
