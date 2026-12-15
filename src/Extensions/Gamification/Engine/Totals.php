<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Writes what a member's ledger rows add up to, under the member's profile lock (specs/gamification.md §4.4 step
 * 3.4, §4.6): the totals as deltas, the level that follows the XP with a LEVEL_UP_REWARD row for a promotion (none
 * for a demotion), and the streak. Shared by the tick and the claims, so both settle a member the same way.
 */
final class Totals
{
    public function __construct(private Ledger $ledger, private ProfileStore $profiles, private ObjectIdGenerator $ids)
    {
    }

    /**
     * Settles the changes of a locked member; writes nothing when nothing changed.
     *
     * @param GamificationProfile $profile The member's row as locked.
     * @param string              $now     `datetime(3)` UTC.
     * @param string              $period  The current site month, `YYYY-MM`.
     * @throws DatabaseError
     */
    public function settle(
        GamificationProfile $profile,
        Changes $changes,
        string $now,
        string $period,
        LevelLadder $levels
    ): void {
        $level = $levels->levelFor($profile->lifetimePoints + $changes->xp);
        $levelId = $level?->id;
        if (null !== $level && $changes->xp > 0 && $levels->isPromotion($profile->currentLevel, $level)) {
            $this->ledger->insert(new LedgerRow(
                $this->ids->generate(),
                $profile->profileId,
                0,
                0,
                LedgerRow::LEVEL_UP_REWARD,
                LedgerRow::SOURCE_SYSTEM,
                $level->id,
                'Level Up: ' . $level->name,
                $now
            ));
        }
        if (!$changes->any() && $levelId === $profile->currentLevel && !$changes->streak->differs($profile->streak)) {
            return;
        }
        $this->profiles->apply(
            $profile->profileId,
            $changes->coins,
            $changes->xp,
            $changes->monthly,
            $period,
            $levelId,
            $changes->streak,
            $now
        );
    }
}
