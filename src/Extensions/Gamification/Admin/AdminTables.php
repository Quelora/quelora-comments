<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * What the admin routes read and write in the extension's tables (specs/gamification.md §6.3–§6.7): rules, levels and
 * quests whole (a site defines a few of each), the totals and ledger flows of the economy, and a member's ledger page.
 * Rows come back as stored; Documents shapes them.
 */
final class AdminTables extends TableAccess
{
    /** Levels and quests read at most: a site defines a handful (the tick reads 200 quests). */
    public const LIMIT = 500;

    /**
     * Every stored rule.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function rules(): array
    {
        $table = $this->table(GamificationTables::RULES);
        $wpdb = $this->db;

        return $this->rows($wpdb->prepare('SELECT * FROM %i LIMIT %d', $table, 100), $table);
    }

    /**
     * The rule of an action type; null when none is stored.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function rule(string $actionType): ?array
    {
        $table = $this->table(GamificationTables::RULES);
        $wpdb = $this->db;

        return $this->row($wpdb->prepare('SELECT * FROM %i WHERE actionType = %s', $table, $actionType), $table);
    }

    /**
     * Stores a new rule.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function insertRule(array $values): void
    {
        $this->insertRow(GamificationTables::RULES, $values);
    }

    /**
     * Changes a stored rule.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function updateRule(string $id, array $values): void
    {
        $this->updateRow(GamificationTables::RULES, $id, $values);
    }

    /**
     * Every level, by threshold.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function levels(): array
    {
        $table = $this->table(GamificationTables::LEVELS);
        $wpdb = $this->db;

        return $this->rows(
            $wpdb->prepare('SELECT * FROM %i ORDER BY minPoints LIMIT %d', $table, self::LIMIT),
            $table
        );
    }

    /**
     * A level; null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function level(string $id): ?array
    {
        $table = $this->table(GamificationTables::LEVELS);
        $wpdb = $this->db;

        return $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);
    }

    /**
     * Stores a new level.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError A DuplicateRow when another level has the threshold.
     */
    public function insertLevel(array $values): void
    {
        $this->insertRow(GamificationTables::LEVELS, $values);
    }

    /**
     * Changes a level.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError A DuplicateRow when another level has the threshold.
     */
    public function updateLevel(string $id, array $values): void
    {
        $this->updateRow(GamificationTables::LEVELS, $id, $values);
    }

    /**
     * Deletes a level; whether it existed.
     *
     * @throws DatabaseError
     */
    public function deleteLevel(string $id): bool
    {
        $table = $this->table(GamificationTables::LEVELS);
        $wpdb = $this->db;

        return 1 === $this->write($wpdb->prepare('DELETE FROM %i WHERE _id = %s', $table, $id), $table, 'delete from');
    }

    /**
     * Every quest, active ones first, then by order (§6.6).
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function quests(): array
    {
        $table = $this->table(GamificationTables::QUESTS);
        $wpdb = $this->db;

        return $this->rows(
            $wpdb->prepare(
                'SELECT * FROM %i ORDER BY active DESC, sort_order, _id LIMIT %d',
                $table,
                self::LIMIT
            ),
            $table
        );
    }

    /**
     * A quest; null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    public function quest(string $id): ?array
    {
        $table = $this->table(GamificationTables::QUESTS);
        $wpdb = $this->db;

        return $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);
    }

    /**
     * Stores a new quest.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function insertQuest(array $values): void
    {
        $this->insertRow(GamificationTables::QUESTS, $values);
    }

    /**
     * Changes a quest.
     *
     * @param array<string, string|int|float|bool|null> $values Columns.
     * @throws DatabaseError
     */
    public function updateQuest(string $id, array $values): void
    {
        $this->updateRow(GamificationTables::QUESTS, $id, $values);
    }

    /**
     * Deletes a quest and the progress rows nobody claimed (claimed ones stay as history, §6.6).
     *
     * @throws DatabaseError
     */
    public function deleteQuest(string $id): void
    {
        $progress = $this->table(GamificationTables::QUEST_PROGRESSES);
        $quests = $this->table(GamificationTables::QUESTS);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare('DELETE FROM %i WHERE quest_id = %s AND isClaimed = 0', $progress, $id),
            $progress,
            'delete from'
        );
        $this->write($wpdb->prepare('DELETE FROM %i WHERE _id = %s', $quests, $id), $quests, 'delete from');
    }

    /**
     * Coins held and XP earned by every member (§6.3 `totalCirculation`, `totalLifetimeMinted`).
     *
     * @return array{int, int}
     * @throws DatabaseError
     */
    public function totals(): array
    {
        $table = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(walletBalance), 0) AS coins, COALESCE(SUM(lifetimePoints), 0) AS xp FROM %i',
                $table
            ),
            $table
        );

        return [(int) ($row['coins'] ?? 0), (int) ($row['xp'] ?? 0)];
    }

    /**
     * Coins minted and burned between two instants (`[from, to)`), in quarter-hour buckets: every site timezone is a
     * whole number of quarter hours from UTC, so the caller can place each bucket in its site day. Rows that move no
     * coin are left out (§6.3).
     *
     * @return list<array{start: int, minted: int, burned: int, count: int}> `start` in Unix seconds.
     * @throws DatabaseError
     */
    public function flows(string $from, string $to): array
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                "SELECT TIMESTAMPDIFF(MINUTE, '1970-01-01 00:00:00', created_at) DIV 15 AS bucket, "
                . 'SUM(GREATEST(amount, 0)) AS minted, SUM(GREATEST(-amount, 0)) AS burned, COUNT(*) AS moves '
                . 'FROM %i WHERE created_at >= %s AND created_at < %s AND amount <> 0 GROUP BY bucket ORDER BY bucket',
                $table,
                $from,
                $to
            ),
            $table
        );

        return array_map(static fn (array $row): array => [
            'start' => (int) $row['bucket'] * 900,
            'minted' => (int) $row['minted'],
            'burned' => (int) $row['burned'],
            'count' => (int) $row['moves'],
        ], $rows);
    }

    /**
     * How many ledger rows a member has.
     *
     * @throws DatabaseError
     */
    public function ledgerCount(string $profileId): int
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare('SELECT COUNT(*) AS rows_count FROM %i WHERE profile_id = %s', $table, $profileId),
            $table
        );

        return (int) ($row['rows_count'] ?? 0);
    }

    /**
     * A page of a member's ledger, newest first.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function ledgerPage(string $profileId, int $offset, int $limit): array
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;

        return $this->rows(
            $wpdb->prepare(
                'SELECT _id, amount, xpAmount, type, source, reference_id, description, created_at FROM %i '
                . 'WHERE profile_id = %s ORDER BY created_at DESC, _id DESC LIMIT %d OFFSET %d',
                $table,
                $profileId,
                $limit,
                $offset
            ),
            $table
        );
    }
}
