<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Claims\StreakBonus;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * The rules and levels the engine applies (specs/gamification.md §3.4, §3.5), read once per run: no cache across
 * runs, so an edited rule applies from the next tick (the cloud's shared cache served stale rules, G8).
 */
final class Catalog extends TableAccess
{
    /**
     * The active rules of supported types, by action type.
     *
     * @return array<string, Rule>
     * @throws DatabaseError
     */
    public function activeRules(): array
    {
        $table = $this->table(GamificationTables::RULES);
        $wpdb = $this->db;
        $rules = [];
        foreach (
            $this->rows(
                $wpdb->prepare(
                    'SELECT actionType, xpReward, coinReward, dailyLimit FROM %i WHERE active = 1',
                    $table
                ),
                $table
            ) as $row
        ) {
            $type = (string) $row['actionType'];
            if (ActionType::isSupported($type)) {
                $rules[$type] = new Rule(
                    $type,
                    (int) $row['xpReward'],
                    (int) $row['coinReward'],
                    (int) $row['dailyLimit']
                );
            }
        }

        return $rules;
    }

    /**
     * What a streak claim pays (§4.8): the `STREAK_BONUS` rule, active or not, or the defaults when it is missing.
     *
     * @throws DatabaseError
     */
    public function streakBonus(): StreakBonus
    {
        $table = $this->table(GamificationTables::RULES);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT active, xpReward, coinReward FROM %i WHERE actionType = %s',
                $table,
                ActionType::STREAK_BONUS
            ),
            $table
        );

        return null === $row
            ? new StreakBonus(true, StreakBonus::DEFAULT_COINS, StreakBonus::DEFAULT_XP)
            : new StreakBonus(1 === (int) $row['active'], (int) $row['coinReward'], (int) $row['xpReward']);
    }

    /**
     * The levels as stored, by threshold: what the member's state answers (§5.2) and what ladderOf() orders.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function levelRows(): array
    {
        $table = $this->table(GamificationTables::LEVELS);
        $wpdb = $this->db;

        return $this->rows($wpdb->prepare('SELECT * FROM %i ORDER BY minPoints', $table), $table);
    }

    /**
     * The ladder of stored level rows.
     *
     * @param list<array<string, mixed>> $rows Rows of levelRows().
     */
    public static function ladderOf(array $rows): LevelLadder
    {
        return new LevelLadder(array_map(
            static fn (array $row): Level => new Level(
                (string) $row['_id'],
                (string) $row['name'],
                (int) $row['minPoints']
            ),
            $rows
        ));
    }

    /**
     * The levels, by threshold.
     *
     * @throws DatabaseError
     */
    public function ladder(): LevelLadder
    {
        $table = $this->table(GamificationTables::LEVELS);
        $wpdb = $this->db;

        return new LevelLadder(array_map(
            static fn (array $row): Level => new Level(
                (string) $row['_id'],
                (string) $row['name'],
                (int) $row['minPoints']
            ),
            $this->rows($wpdb->prepare('SELECT _id, name, minPoints FROM %i ORDER BY minPoints', $table), $table)
        ));
    }
}
