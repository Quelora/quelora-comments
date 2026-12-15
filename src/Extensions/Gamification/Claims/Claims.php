<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Claims;

use Quelora\Comments\Extensions\Gamification\Engine\Catalog;
use Quelora\Comments\Extensions\Gamification\Engine\Changes;
use Quelora\Comments\Extensions\Gamification\Engine\GamificationProfile;
use Quelora\Comments\Extensions\Gamification\Engine\Ledger;
use Quelora\Comments\Extensions\Gamification\Engine\LedgerRow;
use Quelora\Comments\Extensions\Gamification\Engine\LevelLadder;
use Quelora\Comments\Extensions\Gamification\Engine\ProfileStore;
use Quelora\Comments\Extensions\Gamification\Engine\SiteCalendar;
use Quelora\Comments\Extensions\Gamification\Engine\Streak;
use Quelora\Comments\Extensions\Gamification\Engine\Totals;
use Quelora\Comments\Extensions\Gamification\Quests\ProgressStore;
use Quelora\Comments\Extensions\Gamification\Quests\QuestStore;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Throwable;

/**
 * Streak and quest claims (specs/gamification.md §4.7, §4.8, §5.4), each in one transaction that first locks the
 * member's gamification profile, the row the tick locks while it applies the member's events (§4.4): two claims of
 * one member, or a claim and the tick, run one after the other, and each decides on what the other committed. The
 * cloud read, changed and saved without a guard, so two concurrent claims paid twice (G11).
 *
 * Everything a claim checks is read after that lock (the progress row with a lock of its own), the ledger row, the
 * totals, the level and the claim mark are written before the commit, and a refusal rolls back having written
 * nothing.
 */
final class Claims
{
    public function __construct(
        private Transaction $transaction,
        private ProfileStore $profiles,
        private Catalog $catalog,
        private QuestStore $quests,
        private ProgressStore $progress,
        private Ledger $ledger,
        private Totals $totals,
        private SiteCalendar $calendar,
        private ObjectIdGenerator $ids
    ) {
    }

    /**
     * Claims the member's streak reward for today (§4.8).
     *
     * @param string $now `datetime(3)` UTC.
     * @throws ClaimRefused When it cannot be paid.
     * @throws DatabaseError
     * @throws Throwable Whatever failed, after the rollback.
     */
    public function streak(string $profileId, LevelLadder $levels, string $now): Reward
    {
        return $this->transaction->run(function () use ($profileId, $levels, $now): Reward {
            $profile = $this->locked($profileId);
            $bonus = $this->catalog->streakBonus();
            if (!$bonus->active) {
                throw ClaimRefused::streakDisabled();
            }
            $today = $this->calendar->day($now);
            $streak = $profile->streak;
            $refusal = StreakBonus::refusal($streak, $today, $this->calendar->previousDay($today));
            if (null !== $refusal) {
                throw $refusal;
            }
            $weekly = StreakBonus::isWeekly($streak);
            $row = new LedgerRow(
                $this->ids->generate(),
                $profileId,
                $bonus->coinsFor($streak),
                $bonus->xpFor($streak),
                LedgerRow::STREAK_BONUS,
                LedgerRow::SOURCE_USER_ACTION,
                null,
                $weekly ? 'Weekly Streak Claim: Cycle Reset' : sprintf('Streak Claim: %d days', $streak->current),
                $now
            );

            return $this->pay($profile, $row, $streak->claimed($today, $weekly), $levels, $now);
        });
    }

    /**
     * Claims a quest in its current period (§4.7, §5.4).
     *
     * @param string|null $questId The quest `_id`; null when the request's id was not one.
     * @param string      $now     `datetime(3)` UTC.
     * @throws ClaimRefused When it cannot be paid.
     * @throws DatabaseError
     * @throws Throwable Whatever failed, after the rollback.
     */
    public function quest(string $profileId, ?string $questId, LevelLadder $levels, string $now): Reward
    {
        return $this->transaction->run(function () use ($profileId, $questId, $levels, $now): Reward {
            $profile = $this->locked($profileId);
            $quest = null === $questId ? null : $this->quests->find($questId);
            if (null === $quest || !$quest->isOpenAt($now)) {
                throw ClaimRefused::noQuest();
            }
            $progress = $this->progress->lock($profileId, $quest->id, $quest->period($this->calendar, $now));
            if (null === $progress) {
                throw ClaimRefused::noProgress();
            }
            if ($progress->claimed) {
                throw ClaimRefused::questClaimed();
            }
            // The quest's current target, which the admin may have changed since the row was counted (G12).
            if ($progress->count < $quest->target) {
                throw ClaimRefused::notCompleted();
            }
            $this->progress->claim($progress, $quest, $now);
            $row = new LedgerRow(
                $this->ids->generate(),
                $profileId,
                $quest->rewardCoins,
                $quest->rewardXp,
                LedgerRow::QUEST_REWARD,
                LedgerRow::SOURCE_USER_ACTION,
                $quest->id,
                'Quest: ' . $quest->title,
                $now
            );

            return $this->pay($profile, $row, $profile->streak, $levels, $now);
        });
    }

    /**
     * The member's locked gamification profile: a member who never earned anything has none, and nothing to claim.
     *
     * @throws ClaimRefused
     * @throws DatabaseError
     */
    private function locked(string $profileId): GamificationProfile
    {
        $profile = $this->profiles->lockExisting($profileId);
        if (null === $profile) {
            throw ClaimRefused::noProfile();
        }

        return $profile;
    }

    /**
     * Writes the reward's ledger row and settles the member: totals, this month's points (the row is of now), the
     * level and the streak.
     *
     * @throws DatabaseError
     */
    private function pay(
        GamificationProfile $profile,
        LedgerRow $row,
        Streak $streak,
        LevelLadder $levels,
        string $now
    ): Reward {
        $this->ledger->insert($row);
        $changes = new Changes($streak);
        $changes->add($row, true);
        $this->totals->settle($profile, $changes, $now, $this->calendar->month($now), $levels);

        return new Reward($row->amount, $row->xpAmount);
    }
}
