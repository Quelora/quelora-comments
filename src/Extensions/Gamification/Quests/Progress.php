<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Quests;

/**
 * A member's progress in one period of a quest, `quelora_gamification_quest_progresses` (specs/gamification.md §3.8).
 *
 * @immutable
 */
final class Progress
{
    /**
     * @param string $id        `_id`.
     * @param string $questId   The quest.
     * @param string $periodId  `YYYY-MM-DD`, `YYYY-Wn` or `LIFETIME`.
     * @param int    $count     Actions counted (`currentCount`); below 0 only for an INFINITE quest that lost, after
     *                          a claim, an action the claim had used (§4.3).
     * @param bool   $claimed   Whether the period was claimed (`isClaimed`; never for an INFINITE quest).
     */
    public function __construct(
        public string $id,
        public string $questId,
        public string $periodId,
        public int $count,
        public bool $claimed
    ) {
    }

    /**
     * A row read back.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['_id'],
            (string) $row['quest_id'],
            (string) $row['periodId'],
            (int) $row['currentCount'],
            1 === (int) $row['isClaimed']
        );
    }
}
