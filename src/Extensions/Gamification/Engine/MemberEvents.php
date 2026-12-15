<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Extensions\Gamification\ActionType;
use Quelora\Comments\Extensions\Gamification\Events\EventQueue;
use Quelora\Comments\Extensions\Gamification\Events\Outcome;
use Quelora\Comments\Extensions\Gamification\Events\QueuedEvent;
use Quelora\Comments\Extensions\Gamification\Quests\ProgressStore;
use Quelora\Comments\Extensions\Gamification\Quests\Quest;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Throwable;

/**
 * Applies one member's pending events, in order, in one transaction (specs/gamification.md §4.3–§4.8): the ledger
 * rows, the quest counts, the totals, the streak, the level and each event's processed mark commit together or not
 * at all, so a run that dies leaves the events pending and the next one applies them once.
 *
 * - A grant pays only when its subject has no live grant (replays, second shares and bookmarks pay nothing), within
 *   the rule's daily cap counted from the ledger in the site day of the event. Paid or not, an own action moves the
 *   streak and the grant counts for each open quest of its type, in the quest's period of the event.
 * - A revoke cancels exactly what its grant wrote: the negated ledger row, nothing when the grant paid nothing (a
 *   capped like never drains the receiver, G3), and the grant's quest counts in periods that are still current and
 *   not claimed. Without its grant (pruned), it cancels the subject's unreversed EARN row.
 * - The level follows the XP; a promotion caused by earned XP writes a LEVEL_UP_REWARD row, a demotion writes none.
 */
final class MemberEvents
{
    public function __construct(
        private Transaction $transaction,
        private EventQueue $queue,
        private Ledger $ledger,
        private ProfileStore $profiles,
        private Members $members,
        private SiteCalendar $calendar,
        private ObjectIdGenerator $ids,
        private ProgressStore $progress,
        private Totals $totals
    ) {
    }

    /**
     * Applies the member's events.
     *
     * @param list<QueuedEvent> $events In occurrence order, all for this member.
     * @throws Throwable Whatever failed, after the member's transaction rolled back.
     */
    public function apply(string $profileId, array $events, Run $run): void
    {
        $state = $this->members->state($profileId);
        $this->transaction->run(function () use ($profileId, $events, $run, $state): void {
            if (Members::GONE === $state) {
                foreach ($events as $event) {
                    $this->processed($event, Outcome::skipped(Outcome::NO_PROFILE), $run);
                }

                return;
            }
            $profile = $this->profiles->lock($profileId, $run->period, $run->now);
            $changes = new Changes($profile->streak);
            foreach ($events as $event) {
                $outcome = $event->isGrant()
                    ? $this->grant($event, Members::BANNED === $state, $changes, $run)
                    : $this->revoke($event, $changes, $run);
                $this->processed($event, $outcome, $run);
            }
            $this->totals->settle($profile, $changes, $run->now, $run->period, $run->levels);
        });
    }

    /**
     * A grant (§4.3, §4.5, §4.8).
     *
     * @throws DatabaseError
     */
    private function grant(QueuedEvent $event, bool $banned, Changes $changes, Run $run): Outcome
    {
        if ($banned) {
            return Outcome::skipped(Outcome::BANNED);
        }
        if (null !== $this->queue->liveGrant($event->subjectKey)) {
            return Outcome::skipped(Outcome::DUPLICATE);
        }
        $day = $this->calendar->day($event->occurredAt);
        $streak = ActionType::isOwnAction($event->actionType) && $this->activity($event, $day, $changes);
        $quests = $this->countQuests($event, $run);
        $rule = $run->rule($event->actionType);
        if (null === $rule || !$rule->pays()) {
            return new Outcome(null, $quests, $streak, Outcome::NO_REWARD);
        }
        if ($rule->dailyLimit > 0) {
            [$from, $to] = $this->calendar->bounds($day);
            if ($this->ledger->earnedBetween($event->profileId, $event->actionType, $from, $to) >= $rule->dailyLimit) {
                return new Outcome(null, $quests, $streak, Outcome::DAILY_CAP);
            }
        }
        $row = new LedgerRow(
            $this->ids->generate(),
            $event->profileId,
            $rule->coinReward,
            $rule->xpReward,
            LedgerRow::EARN,
            $event->actionType,
            $event->referenceId,
            'Reward: ' . $event->actionType,
            $event->occurredAt,
            $event->id,
            $event->subjectKey
        );
        $this->ledger->insert($row);
        $changes->add($row, $this->calendar->month($row->createdAt) === $run->period);

        return new Outcome($row->id, $quests, $streak);
    }

    /**
     * Counts a grant for each open quest of its type (§4.7), in the quest's period of the event.
     *
     * @return list<array{quest_id: string, periodId: string}> The progress rows counted.
     * @throws DatabaseError
     */
    private function countQuests(QueuedEvent $event, Run $run): array
    {
        $counted = [];
        foreach ($run->quests as $quest) {
            if (!$quest->counts($event->actionType, $event->occurredAt)) {
                continue;
            }
            $period = $quest->period($this->calendar, $event->occurredAt);
            $this->progress->count($event->profileId, $quest, $period, $run->now);
            $counted[] = ['quest_id' => $quest->id, 'periodId' => $period];
        }

        return $counted;
    }

    /**
     * Takes back a grant's quest counts (§4.3): only in periods that are still current at the revoke, and only from
     * rows not claimed (a claimed period keeps what it paid for).
     *
     * @param list<array{quest_id: string, periodId: string}> $counted What the grant counted.
     * @return list<array{quest_id: string, periodId: string}> The progress rows uncounted.
     * @throws DatabaseError
     */
    private function uncountQuests(QueuedEvent $event, array $counted, Run $run): array
    {
        $uncounted = [];
        foreach ($counted as $row) {
            if (!Quest::isCurrent($row['periodId'], $this->calendar, $event->occurredAt)) {
                continue;
            }
            $debt = true === $run->quest($row['quest_id'])?->repeats();
            if ($this->progress->uncount($event->profileId, $row['quest_id'], $row['periodId'], $debt, $run->now)) {
                $uncounted[] = $row;
            }
        }

        return $uncounted;
    }

    /**
     * A revoke (§4.3): cancels its live grant, or the subject's unreversed EARN row when the grant was pruned.
     *
     * @throws DatabaseError
     */
    private function revoke(QueuedEvent $event, Changes $changes, Run $run): Outcome
    {
        $grant = $this->queue->liveGrant($event->subjectKey);
        if (null !== $grant) {
            $penalty = null;
            $earned = null === $grant['outcome']->ledger ? null : $this->ledger->find($grant['outcome']->ledger);
            if (null !== $earned && !$this->ledger->isReversed($earned->id)) {
                $penalty = $this->reverse($earned, $event, $changes, $run);
            }
            $quests = $this->uncountQuests($event, $grant['outcome']->quests, $run);
            $this->queue->markReversed($grant['id'], $run->now);

            return new Outcome($penalty, $quests, false, null, $grant['id']);
        }
        $earned = $this->ledger->unreversedEarn($event->profileId, $event->subjectKey);
        if (null !== $earned) {
            return new Outcome($this->reverse($earned, $event, $changes, $run));
        }

        return Outcome::skipped(Outcome::NOTHING_TO_REVERSE);
    }

    /**
     * Writes the reversal of an EARN row: the same amounts negated, uncapped, even when the coins were spent.
     *
     * @return string The reversal's `_id`.
     * @throws DatabaseError
     */
    private function reverse(LedgerRow $earned, QueuedEvent $event, Changes $changes, Run $run): string
    {
        $row = new LedgerRow(
            $this->ids->generate(),
            $event->profileId,
            -$earned->amount,
            -$earned->xpAmount,
            LedgerRow::PENALTY,
            $event->actionType,
            $earned->referenceId,
            'Reversal: ' . $event->actionType,
            $event->occurredAt,
            $event->id,
            $event->subjectKey,
            $earned->id
        );
        $this->ledger->insert($row);
        // The monthly points lose it only when the reversed row counted in this month's points.
        $changes->add($row, $this->calendar->month($earned->createdAt) === $run->period);

        return $row->id;
    }

    /**
     * An activity of the member's own on a day (§4.8): returns whether it moved the streak; a freeze it spends is a
     * SPEND row with zero amounts, as the cloud writes it.
     *
     * @throws DatabaseError
     */
    private function activity(QueuedEvent $event, string $day, Changes $changes): bool
    {
        $after = $changes->streak->after($day, $this->calendar->previousDay($day));
        if (!$after->differs($changes->streak)) {
            return false;
        }
        if ($after->freezeUsed) {
            $this->ledger->insert(new LedgerRow(
                $this->ids->generate(),
                $event->profileId,
                0,
                0,
                LedgerRow::SPEND,
                LedgerRow::SOURCE_SYSTEM,
                null,
                'Streak Freeze Used',
                $event->occurredAt
            ));
        }
        $changes->streak = $after;

        return true;
    }

    /**
     * Marks an event processed, or rolls the member back when another run processed it first.
     *
     * @throws DatabaseError
     */
    private function processed(QueuedEvent $event, Outcome $outcome, Run $run): void
    {
        if (!$this->queue->markProcessed($event->id, $run->now, $outcome)) {
            throw new DatabaseError('A gamification event was applied by another run.');
        }
    }
}
