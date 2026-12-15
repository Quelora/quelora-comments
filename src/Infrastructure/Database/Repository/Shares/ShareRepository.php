<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Shares;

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
 * `quelora_profile_shares` and the share write paths (specs/data-model.md §6.3, §12.1).
 *
 * `posts.sharesCount` counts every share, anonymous ones included (they have no row), so it is the post's total
 * and never goes down: its recount is `GREATEST(stored, rows)` (§12.3). `profiles.sharesCount` follows the rows,
 * like the original's save and document-delete hooks.
 */
final class ShareRepository extends Repository
{
    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Counters          $counters    Counter updates.
     * @param Transaction       $transaction Transaction around each write and its counters.
     * @param Clock             $clock       Time source for stored dates.
     * @param ObjectIdGenerator $ids         Ids of rows created by share().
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
     * Stores a share: post `sharesCount` + 1 and sharer `sharesCount` + 1.
     *
     * @throws DuplicateRow  On `PRIMARY` (the table has no other unique index: every click is a share).
     * @throws DatabaseError
     */
    public function insert(ShareRecord $share): void
    {
        $this->transaction->run(function () use ($share): void {
            $this->insertRow(TableRegistry::PROFILE_SHARES, [
                '_id' => $share->id,
                'profile_id' => $share->profileId,
                'post_id' => $share->postId,
                'created_at' => $share->createdAt,
            ]);
            $this->counters->add(TableRegistry::POSTS, 'sharesCount', $share->postId, 1);
            $this->counters->add(TableRegistry::PROFILES, 'sharesCount', $share->profileId, 1);
        });
    }

    /**
     * Records one share of a post (`sharePost`): a row for a logged-in profile, only the post counter for an
     * anonymous visitor. The caller resolves the post and, when logged in, the profile.
     *
     * @param string|null $profileId The sharer, or null for an anonymous share.
     * @return int|null The post's `sharesCount` after the share; null when the post does not exist.
     * @throws DatabaseError
     */
    public function share(?string $profileId, string $postId): ?int
    {
        return $this->transaction->run(function () use ($profileId, $postId): ?int {
            if (null === $profileId) {
                $this->counters->add(TableRegistry::POSTS, 'sharesCount', $postId, 1);
            } else {
                $this->insert(new ShareRecord(
                    $this->ids->generate(),
                    $profileId,
                    $postId,
                    SqlDateTime::fromMilliseconds($this->clock->milliseconds())
                ));
            }

            return $this->counters->value(TableRegistry::POSTS, 'sharesCount', $postId);
        });
    }

    /**
     * Removes a share row: sharer `sharesCount` - 1 (the original's document-delete hook). The post total is kept,
     * see the class description. No route deletes shares; this serves personal-data erasure.
     *
     * @throws DatabaseError
     */
    public function delete(ShareRecord $share): bool
    {
        return $this->transaction->run(function () use ($share): bool {
            $deleted = $this->deleteById(TableRegistry::PROFILE_SHARES, $share->id);
            if ($deleted) {
                $this->counters->add(TableRegistry::PROFILES, 'sharesCount', $share->profileId, -1);
            }

            return $deleted;
        });
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?ShareRecord
    {
        $table = $this->table(TableRegistry::PROFILE_SHARES);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ShareRecord::fromRow($row);
    }

    /**
     * A page of a profile's shares, newest first, after `$lastId` (§4.4, `getMore*`).
     *
     * @return list<ShareRecord>
     * @throws DatabaseError
     */
    public function pageByProfile(string $profileId, ?string $lastId, int $limit): array
    {
        $rows = $this->pageByOwner(TableRegistry::PROFILE_SHARES, 'profile_id', $profileId, $lastId, $limit);

        return array_map(static fn (array $row): ShareRecord => ShareRecord::fromRow($row), $rows);
    }

    /**
     * A page of a profile's shares of posts matching `$contains`, newest first, after `$lastId` (the `type=shares`
     * search of a profile).
     *
     * @return list<ShareRecord>
     * @throws DatabaseError
     */
    public function searchByProfile(string $profileId, ?string $lastId, string $contains, int $limit): array
    {
        $rows = $this->searchPostsOfOwner(TableRegistry::PROFILE_SHARES, $profileId, $lastId, $contains, $limit);

        return array_map(static fn (array $row): ShareRecord => ShareRecord::fromRow($row), $rows);
    }
}
// phpcs:enable
