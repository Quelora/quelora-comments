<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * A member's totals, level and streak, `quelora_gamification_profiles` (specs/gamification.md §3.3), as the engine
 * reads it under its row lock.
 *
 * @immutable
 */
final class GamificationProfile
{
    /**
     * @param string      $id             `_id`.
     * @param string      $profileId      The member (`profile_id`).
     * @param int         $walletBalance  Coins.
     * @param int         $lifetimePoints XP, which decides the level.
     * @param int         $monthlyPoints  XP of `monthlyPeriod`.
     * @param string      $monthlyPeriod  `YYYY-MM` (site timezone) the monthly points belong to.
     * @param string|null $currentLevel   The level `_id`.
     * @param Streak      $streak         The streak and the freezes in reserve.
     * @param string|null $frame          The equipped frame's image (`equippedFrame.assetUrl`), null for none.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public int $walletBalance,
        public int $lifetimePoints,
        public int $monthlyPoints,
        public string $monthlyPeriod,
        public ?string $currentLevel,
        public Streak $streak,
        public ?string $frame = null
    ) {
    }

    /**
     * The monthly points of a period: the stored value when it is the stored period, else 0 (the lazy reset of
     * §3.3: no job resets them, the first write of a new month does).
     *
     * @param string $period `YYYY-MM`.
     */
    public function monthlyPointsIn(string $period): int
    {
        return $period === $this->monthlyPeriod ? $this->monthlyPoints : 0;
    }

    /**
     * A row read back.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $level = $row['currentLevel'] ?? null;
        $last = $row['streaks_lastActionDate'] ?? null;
        $claimed = $row['streaks_lastClaimDate'] ?? null;
        $frame = $row['equippedFrame_assetUrl'] ?? null;

        return new self(
            (string) $row['_id'],
            (string) $row['profile_id'],
            (int) $row['walletBalance'],
            (int) $row['lifetimePoints'],
            (int) $row['monthlyPoints'],
            (string) $row['monthly_period'],
            null === $level ? null : (string) $level,
            new Streak(
                (int) $row['streaks_current'],
                (int) $row['streaks_longest'],
                null === $last ? null : (string) $last,
                (int) $row['streaks_freezeInventory'],
                false,
                null === $claimed ? null : (string) $claimed
            ),
            null === $frame ? null : (string) $frame
        );
    }
}
