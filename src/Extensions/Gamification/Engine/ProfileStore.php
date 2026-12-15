<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

/**
 * `quelora_gamification_profiles` (specs/gamification.md §3.3). One row per member who earned anything, created on
 * the member's first event. Totals change only by `SET x = x + delta` under the row lock of the transaction that
 * writes their ledger rows (§4.4), never read-modify-write; the monthly points restart when a write lands in a new
 * month (the lazy reset).
 */
final class ProfileStore extends TableAccess
{
    /**
     * @param ObjectIdGenerator $ids `_id` of new rows.
     */
    public function __construct(wpdb $db, GamificationTables $tables, private ObjectIdGenerator $ids)
    {
        parent::__construct($db, $tables);
    }

    /**
     * Reads the member's row with a row lock held until the transaction ends, creating it first when it does not
     * exist (`INSERT IGNORE`, then the locked read again): the tick, claims and purchases of one member serialize on
     * it. An existing row is locked by the first read alone, so the lock is never a shared one upgraded to an
     * exclusive one, which could deadlock against a claim waiting for the same row.
     *
     * @param string $period The current `YYYY-MM`, for a new row.
     * @param string $now    `datetime(3)` UTC.
     * @throws DatabaseError Also when the row cannot be read back.
     */
    public function lock(string $profileId, string $period, string $now): GamificationProfile
    {
        $profile = $this->lockExisting($profileId);
        if (null !== $profile) {
            return $profile;
        }
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (_id, profile_id, monthly_period, milestones, updated_at) '
                . "VALUES (%s, %s, %s, '{}', %s)",
                $table,
                $this->ids->generate(),
                $profileId,
                $period,
                $now
            ),
            $table,
            'insert into'
        );
        $profile = $this->lockExisting($profileId);
        if (null === $profile) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged.
            throw new DatabaseError(sprintf('The row of %s for a member could not be read back.', $table));
        }

        return $profile;
    }

    /**
     * Reads the member's row with a row lock held until the transaction ends, without creating it: what a claim
     * needs (§5.4), since a member who never earned anything has nothing to claim. Null when there is no row.
     *
     * @throws DatabaseError
     */
    public function lockExisting(string $profileId): ?GamificationProfile
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare('SELECT * FROM %i WHERE profile_id = %s FOR UPDATE', $table, $profileId),
            $table
        );

        return null === $row ? null : GamificationProfile::fromRow($row);
    }

    /**
     * Reads the member's row without a lock, for an answer; null when there is none.
     *
     * @throws DatabaseError
     */
    public function find(string $profileId): ?GamificationProfile
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $row = $this->row($wpdb->prepare('SELECT * FROM %i WHERE profile_id = %s', $table, $profileId), $table);

        return null === $row ? null : GamificationProfile::fromRow($row);
    }

    /**
     * Applies a member's changes in one statement: coins and XP as deltas, the monthly points as a delta on the
     * current period (0 first when the stored period is older), the level and the streak as values (the row is
     * locked).
     *
     * @param int         $coins   Coin delta.
     * @param int         $xp      XP delta.
     * @param int         $monthly XP delta of the current period.
     * @param string      $period  The current `YYYY-MM`.
     * @param string|null $level   The new `currentLevel`.
     * @param string      $now     `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function apply(
        string $profileId,
        int $coins,
        int $xp,
        int $monthly,
        string $period,
        ?string $level,
        Streak $streak,
        string $now
    ): void {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'UPDATE %i SET walletBalance = walletBalance + %d, lifetimePoints = lifetimePoints + %d, '
                . 'monthlyPoints = IF(monthly_period = %s, monthlyPoints, 0) + %d, monthly_period = %s, '
                . "currentLevel = NULLIF(%s, ''), streaks_current = %d, streaks_longest = %d, "
                . "streaks_lastActionDate = NULLIF(%s, ''), streaks_freezeInventory = %d, "
                . "streaks_lastClaimDate = NULLIF(%s, ''), updated_at = %s WHERE profile_id = %s",
                $table,
                $coins,
                $xp,
                $period,
                $monthly,
                $period,
                (string) $level,
                $streak->current,
                $streak->longest,
                (string) $streak->lastActionDate,
                $streak->freezes,
                (string) $streak->lastClaimDate,
                $now,
                $profileId
            ),
            $table,
            'update'
        );
    }

    /**
     * Takes coins for a purchase, only while the balance covers them (§5.8): the row is locked, so this is a second
     * guard, and a balance never goes below zero. Whether the coins were taken.
     *
     * @param int    $coins More than 0.
     * @param string $now   `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function spend(string $profileId, int $coins, string $now): bool
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;

        return 1 === $this->write(
            $wpdb->prepare(
                'UPDATE %i SET walletBalance = walletBalance - %d, updated_at = %s WHERE profile_id = %s '
                . 'AND walletBalance >= %d',
                $table,
                $coins,
                $now,
                $profileId,
                $coins
            ),
            $table,
            'update'
        );
    }

    /**
     * Sets the equipped frame (§5.9, §5.10): its image and shape, or none (`NULL`, `CIRCULAR`).
     *
     * @param string|null $assetUrl The frame's image path; null for none.
     * @param string      $now      `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function setFrame(string $profileId, ?string $assetUrl, string $shape, string $now): void
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                "UPDATE %i SET equippedFrame_assetUrl = NULLIF(%s, ''), equippedFrame_shape = %s, updated_at = %s "
                . 'WHERE profile_id = %s',
                $table,
                (string) $assetUrl,
                $shape,
                $now,
                $profileId
            ),
            $table,
            'update'
        );
    }

    /**
     * Adds a streak freeze to the member's reserve (a used `STREAK_FREEZE`, §9.5).
     *
     * @param string $now `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function addFreeze(string $profileId, string $now): void
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'UPDATE %i SET streaks_freezeInventory = streaks_freezeInventory + 1, updated_at = %s '
                . 'WHERE profile_id = %s',
                $table,
                $now,
                $profileId
            ),
            $table,
            'update'
        );
    }

    /**
     * A page of rows by `_id` after a cursor, for the relevel job: `_id`, XP and level only.
     *
     * @param string $after The last `_id` of the previous page; '' for the first.
     * @return list<array{id: string, points: int, level: string|null}>
     * @throws DatabaseError
     */
    public function levelsAfter(string $after, int $limit): array
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                'SELECT _id, lifetimePoints, currentLevel FROM %i WHERE _id > %s ORDER BY _id LIMIT %d',
                $table,
                $after,
                max(1, $limit)
            ),
            $table
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['_id'],
            'points' => (int) $row['lifetimePoints'],
            'level' => null === $row['currentLevel'] ? null : (string) $row['currentLevel'],
        ], $rows);
    }

    /**
     * Sets the level of the given rows, only where their XP still falls in the level's range (a tick may have moved
     * them since they were read).
     *
     * @param list<string> $ids  Row `_id`s.
     * @param string|null  $level The level, null for none.
     * @param int          $min   Lowest XP of the range.
     * @param int|null     $below XP the range stops below; null for no end.
     * @return int Rows changed.
     * @throws DatabaseError
     */
    public function setLevel(array $ids, ?string $level, int $min, ?int $below): int
    {
        if ([] === $ids) {
            return 0;
        }
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $arguments = [$table, (string) $level, $min, null === $below ? PHP_INT_MAX : $below, ...$ids];

        return $this->write(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per id, above.
            $wpdb->prepare(
                "UPDATE %i SET currentLevel = NULLIF(%s, '') WHERE lifetimePoints >= %d AND lifetimePoints < %d "
                . 'AND _id IN (' . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                $arguments
            ),
            $table,
            'update'
        );
    }
}
