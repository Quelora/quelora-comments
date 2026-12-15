<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Extensions\Gamification\Quests\Quest;

/**
 * What one tick reads once and applies to every member of its batch (specs/gamification.md §4.4 step 1): the time,
 * the current month, the active rules and the levels.
 *
 * @immutable
 */
final class Run
{
    /**
     * @param string              $now    `datetime(3)` UTC.
     * @param string              $period The site month of `now`, `YYYY-MM`.
     * @param array<string, Rule> $rules  Active rules by action type.
     * @param LevelLadder         $levels The levels.
     * @param list<Quest>         $quests The active quests.
     */
    public function __construct(
        public string $now,
        public string $period,
        public array $rules,
        public LevelLadder $levels,
        public array $quests = []
    ) {
    }

    /**
     * An active quest by id, if any.
     */
    public function quest(string $id): ?Quest
    {
        foreach ($this->quests as $quest) {
            if ($quest->id === $id) {
                return $quest;
            }
        }

        return null;
    }

    /**
     * The active rule of an action type, if any.
     */
    public function rule(string $actionType): ?Rule
    {
        return $this->rules[$actionType] ?? null;
    }
}
