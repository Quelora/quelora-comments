<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Blocks;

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
 * `quelora_profile_blocks`, `blockMember` and `unBlockMember` (specs/data-model.md §6.4, §12.1).
 *
 * The blocker's `blockedCount` follows the rows both ways. The original never decrements it on unblock, because it
 * deletes with a query-level `deleteOne` that skips the counter hook (§17-D4); decision D6 asks for the decrement.
 * MemberBlocks also ends the follows and pending follow requests between both members in the same transaction
 * (decision D89).
 */
final class BlockRepository extends Repository
{
    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Counters          $counters    Counter updates.
     * @param Transaction       $transaction Transaction around each write and its counter.
     * @param Clock             $clock       Time source for stored dates.
     * @param ObjectIdGenerator $ids         Ids of rows created by block().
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
     * Stores a block: blocker `blockedCount` + 1.
     *
     * @throws DuplicateRow  On `PRIMARY`, or `blocker_blocked` when the block exists.
     * @throws DatabaseError
     */
    public function insert(BlockRecord $block): void
    {
        $this->transaction->run(function () use ($block): void {
            $this->insertRow(TableRegistry::PROFILE_BLOCKS, [
                '_id' => $block->id,
                'blocker_id' => $block->blockerId,
                'blocked_id' => $block->blockedId,
                'blocked_author' => $block->blockedAuthor,
                'created_at' => $block->createdAt,
                'reason' => $block->reason,
            ]);
            $this->counters->add(TableRegistry::PROFILES, 'blockedCount', $block->blockerId, 1);
        });
    }

    /**
     * `blockMember`: blocks unless the block exists.
     *
     * @param string $blockedAuthor The blocked profile's `author`, copied into the row.
     * @return bool False when the block already existed.
     * @throws DuplicateRow  When a concurrent request created the block first.
     * @throws DatabaseError
     */
    public function block(string $blockerId, string $blockedId, string $blockedAuthor): bool
    {
        return $this->transaction->run(function () use ($blockerId, $blockedId, $blockedAuthor): bool {
            if (null !== $this->find($blockerId, $blockedId, true)) {
                return false;
            }
            $this->insert(new BlockRecord(
                $this->ids->generate(),
                $blockerId,
                $blockedId,
                $blockedAuthor,
                SqlDateTime::fromMilliseconds($this->clock->milliseconds())
            ));

            return true;
        });
    }

    /**
     * `unBlockMember`: removes the block and decrements the blocker's `blockedCount` (D6).
     *
     * @return bool Whether a block existed.
     * @throws DatabaseError
     */
    public function unblock(string $blockerId, string $blockedId): bool
    {
        return $this->transaction->run(function () use ($blockerId, $blockedId): bool {
            $block = $this->find($blockerId, $blockedId, true);
            if (null === $block) {
                return false;
            }
            $deleted = $this->deleteById(TableRegistry::PROFILE_BLOCKS, $block->id);
            if ($deleted) {
                $this->counters->add(TableRegistry::PROFILES, 'blockedCount', $blockerId, -1);
            }

            return $deleted;
        });
    }

    /**
     * Static `isBlocked`.
     *
     * @throws DatabaseError
     */
    public function isBlocked(string $blockerId, string $blockedId): bool
    {
        $table = $this->table(TableRegistry::PROFILE_BLOCKS);
        $wpdb = $this->db;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE blocker_id = %s AND blocked_id = %s LIMIT 1',
                $table,
                Guard::objectId($blockerId),
                Guard::objectId($blockedId)
            )
        );
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * The block of one profile by another, if any.
     *
     * @param bool $forUpdate Lock the row (or the gap where it would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function find(string $blockerId, string $blockedId, bool $forUpdate = false): ?BlockRecord
    {
        $table = $this->table(TableRegistry::PROFILE_BLOCKS);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE blocker_id = %s AND blocked_id = %s FOR UPDATE',
                    $table,
                    Guard::objectId($blockerId),
                    Guard::objectId($blockedId)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE blocker_id = %s AND blocked_id = %s',
                    $table,
                    Guard::objectId($blockerId),
                    Guard::objectId($blockedId)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : BlockRecord::fromRow($row);
    }

    /**
     * Every block a profile made, oldest first (the original's natural order), read in pages of MAX_PAGE and
     * capped at `$max` rows: the blocked list is not paginated, yet every query keeps a hard limit.
     *
     * @return list<BlockRecord>
     * @throws DatabaseError
     */
    public function listByBlocker(string $blockerId, int $max = 1000): array
    {
        $table = $this->table(TableRegistry::PROFILE_BLOCKS);
        $blocks = [];
        // Empty string: sorts before every id in ascii_bin, so the first page starts at the beginning.
        $after = '';
        while (count($blocks) < $max) {
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE blocker_id = %s AND _id > %s ORDER BY _id ASC LIMIT %d',
                    $table,
                    Guard::objectId($blockerId),
                    $after,
                    self::limit($max - count($blocks))
                ),
                ARRAY_A
            );
            $page = array_map(
                static fn (array $row): BlockRecord => BlockRecord::fromRow($row),
                $this->allRows($rows, $table)
            );
            array_push($blocks, ...$page);
            if (count($page) < self::MAX_PAGE) {
                break;
            }
            $after = $page[count($page) - 1]->id;
        }

        return $blocks;
    }

    /**
     * A page of the profiles a profile blocks, newest first, after `$lastId` (§4.4, `getMore*`).
     *
     * @return list<BlockRecord>
     * @throws DatabaseError
     */
    public function pageByBlocker(string $blockerId, ?string $lastId, int $limit): array
    {
        $rows = $this->pageByOwner(TableRegistry::PROFILE_BLOCKS, 'blocker_id', $blockerId, $lastId, $limit);

        return array_map(static fn (array $row): BlockRecord => BlockRecord::fromRow($row), $rows);
    }
}
// phpcs:enable
