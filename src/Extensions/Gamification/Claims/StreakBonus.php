<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Claims;

use Quelora\Comments\Extensions\Gamification\Engine\Streak;

/**
 * The streak reward (specs/gamification.md §4.8): when a member may claim it and what it pays. A claim is open on a
 * day T when the member acted today and has not claimed today, acted yesterday and claimed neither today nor
 * yesterday, or holds a streak of a week or more and has not claimed today. A streak of a week or more pays five
 * times the coins and twice the XP and starts the cycle again.
 *
 * One date format throughout (`YYYY-MM-DD`): the cloud compared two, so only its weekly case ever worked (G1).
 *
 * @immutable
 */
final class StreakBonus
{
    /** Coins of a claim when the site has no `STREAK_BONUS` rule. */
    public const DEFAULT_COINS = 10;

    /** XP of a claim when the site has no `STREAK_BONUS` rule. */
    public const DEFAULT_XP = 50;

    /** Days of a weekly claim. */
    public const WEEK = 7;

    /**
     * @param bool $active Whether claims are open: the rule is active or missing (an inactive rule closes them).
     * @param int  $coins  Coins of a daily claim.
     * @param int  $xp     XP of a daily claim.
     */
    public function __construct(public bool $active, public int $coins, public int $xp)
    {
    }

    /**
     * Whether the member's streak can be claimed today.
     *
     * @param string $today     The site day, `YYYY-MM-DD`.
     * @param string $yesterday The day before.
     */
    public function claimable(Streak $streak, string $today, string $yesterday): bool
    {
        return $this->active && null === self::refusal($streak, $today, $yesterday);
    }

    /**
     * Why the streak cannot be claimed today, as the claim answers it; null when it can (whatever the rule says).
     *
     * @param string $today     The site day, `YYYY-MM-DD`.
     * @param string $yesterday The day before.
     */
    public static function refusal(Streak $streak, string $today, string $yesterday): ?ClaimRefused
    {
        $claimed = $streak->lastClaimDate;
        $last = $streak->lastActionDate;
        if ($claimed !== $today) {
            if ($last === $today || $streak->current >= self::WEEK) {
                return null;
            }
            if ($last === $yesterday && $claimed !== $yesterday) {
                return null;
            }
        }

        return $claimed === $today ? ClaimRefused::streakClaimed() : ClaimRefused::noStreak();
    }

    /**
     * Whether a claim of this streak is the weekly one.
     */
    public static function isWeekly(Streak $streak): bool
    {
        return $streak->current >= self::WEEK;
    }

    /**
     * Coins a claim of this streak pays.
     */
    public function coinsFor(Streak $streak): int
    {
        return self::isWeekly($streak) ? $this->coins * 5 : $this->coins;
    }

    /**
     * XP a claim of this streak pays.
     */
    public function xpFor(Streak $streak): int
    {
        return self::isWeekly($streak) ? $this->xp * 2 : $this->xp;
    }
}
