<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * What a member's events add up to within one run, applied to their row at the end (MemberEvents).
 */
final class Changes
{
    /** Coin delta. */
    public int $coins = 0;

    /** XP delta. */
    public int $xp = 0;

    /** XP delta of the current month. */
    public int $monthly = 0;

    /**
     * @param Streak $streak The streak as it stands after the events applied so far.
     */
    public function __construct(public Streak $streak)
    {
    }

    /**
     * Adds a ledger row's amounts.
     *
     * @param bool $thisMonth Whether its XP counts in the current month's points.
     */
    public function add(LedgerRow $row, bool $thisMonth): void
    {
        $this->coins += $row->amount;
        $this->xp += $row->xpAmount;
        if ($thisMonth) {
            $this->monthly += $row->xpAmount;
        }
    }

    /**
     * Whether any total moves.
     */
    public function any(): bool
    {
        return 0 !== $this->coins || 0 !== $this->xp || 0 !== $this->monthly;
    }
}
