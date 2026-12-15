<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Quests;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * Reads `quelora_gamification_quests` (specs/gamification.md §3.7). The admin writes them (task 7.6); the tick reads
 * the active ones once per run, a claim reads the one it claims, and the member's state lists the active ones.
 */
final class QuestStore extends TableAccess
{
    /**
     * Active quests read at most: a site defines a handful, and the tick and the member's state read them whole.
     */
    public const LIMIT = 200;

    /**
     * The active quests, by `order` (then `_id`, for a stable order).
     *
     * @return list<Quest>
     * @throws DatabaseError
     */
    public function active(): array
    {
        $table = $this->table(GamificationTables::QUESTS);
        $wpdb = $this->db;

        return array_map(
            static fn (array $row): Quest => Quest::fromRow($row),
            $this->rows(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE active = 1 ORDER BY sort_order, _id LIMIT %d',
                    $table,
                    self::LIMIT
                ),
                $table
            )
        );
    }

    /**
     * A quest by id, active or not; null when there is none.
     *
     * @throws DatabaseError
     */
    public function find(string $id): ?Quest
    {
        $table = $this->table(GamificationTables::QUESTS);
        $wpdb = $this->db;
        $row = $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);

        return null === $row ? null : Quest::fromRow($row);
    }
}
