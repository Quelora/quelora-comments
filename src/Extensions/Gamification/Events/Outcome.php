<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Events;

/**
 * What applying a queued event did, stored on its row (specs/gamification.md §3.11): the ledger row it wrote, the
 * quest progress rows it counted (for a revoke: the rows it took a count back from), whether it moved the streak,
 * and why it did nothing when it did not. A revoke reads its grant's outcome to cancel exactly that; it also names
 * the grant it reversed.
 *
 * @immutable
 */
final class Outcome
{
    /** A grant of a subject that already has a live grant: nothing, so shares, bookmarks and replays pay once. */
    public const DUPLICATE = 'duplicate';

    /** A grant past its rule's daily cap. */
    public const DAILY_CAP = 'daily cap';

    /** A grant without an active rule paying anything (it may still count for the streak and quests). */
    public const NO_REWARD = 'no reward';

    /** A grant for a banned member. */
    public const BANNED = 'banned';

    /** An event for a profile that no longer exists or was erased. */
    public const NO_PROFILE = 'no profile';

    /** A revoke that found nothing to cancel. */
    public const NOTHING_TO_REVERSE = 'nothing to reverse';

    /**
     * @param string|null                                  $ledger   The ledger row written (EARN or PENALTY).
     * @param list<array{quest_id: string, periodId: string}> $quests The quest progress rows counted (a revoke:
     *                                                                uncounted).
     * @param bool                                         $streak   Whether it was the day's first activity.
     * @param string|null                                  $skipped  Why it did nothing, one of the constants.
     * @param string|null                                  $reverses For a revoke, the grant it reversed.
     */
    public function __construct(
        public ?string $ledger = null,
        public array $quests = [],
        public bool $streak = false,
        public ?string $skipped = null,
        public ?string $reverses = null
    ) {
    }

    /**
     * An event that did nothing, for this reason.
     */
    public static function skipped(string $reason): self
    {
        return new self(null, [], false, $reason);
    }

    /**
     * The stored form.
     */
    public function toJson(): string
    {
        $data = [
            'ledger' => $this->ledger,
            'quests' => $this->quests,
            'streak' => $this->streak,
            'skipped' => $this->skipped,
        ];
        if (null !== $this->reverses) {
            $data['reverses'] = $this->reverses;
        }

        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * An outcome read back; an unreadable one is empty (nothing to cancel).
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return new self();
        }
        $quests = [];
        foreach (is_array($data['quests'] ?? null) ? $data['quests'] : [] as $quest) {
            if (is_array($quest) && is_string($quest['quest_id'] ?? null) && is_string($quest['periodId'] ?? null)) {
                $quests[] = ['quest_id' => $quest['quest_id'], 'periodId' => $quest['periodId']];
            }
        }

        return new self(
            is_string($data['ledger'] ?? null) ? $data['ledger'] : null,
            $quests,
            true === ($data['streak'] ?? null),
            is_string($data['skipped'] ?? null) ? $data['skipped'] : null,
            is_string($data['reverses'] ?? null) ? $data['reverses'] : null
        );
    }
}
