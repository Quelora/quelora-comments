<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * A member's streak (specs/gamification.md §4.8): consecutive site days with an activity of their own. The first
 * activity of a day continues the streak from the day before, or bridges a gap with a streak freeze when the member
 * has one, or starts it again at 1. Later activities of the same day change nothing.
 *
 * @immutable
 */
final class Streak
{
    /**
     * @param int         $current        Days in a row, `streaks_current`.
     * @param int         $longest        The longest run so far.
     * @param string|null $lastActionDate The last activity day, `YYYY-MM-DD`.
     * @param int         $freezes        Streak freezes in reserve.
     * @param bool        $freezeUsed     Whether the last activity spent a freeze (a SPEND row with zero amounts).
     * @param string|null $lastClaimDate  The day of the last streak claim, `YYYY-MM-DD` (§4.8); activities keep it.
     */
    public function __construct(
        public int $current = 0,
        public int $longest = 0,
        public ?string $lastActionDate = null,
        public int $freezes = 0,
        public bool $freezeUsed = false,
        public ?string $lastClaimDate = null
    ) {
    }

    /**
     * The streak after an activity on a day; the same streak when it is not the day's first activity (or an older
     * day than the last one recorded).
     *
     * @param string $day       The activity's site day, `YYYY-MM-DD`.
     * @param string $yesterday The day before it.
     */
    public function after(string $day, string $yesterday): self
    {
        $last = $this->lastActionDate;
        if (null !== $last && $last >= $day) {
            return $this->unchanged();
        }
        $freezes = $this->freezes;
        $freezeUsed = false;
        if ($last === $yesterday) {
            $current = $this->current + 1;
        } elseif (null !== $last && $freezes > 0) {
            // A freeze bridges a gap of any length (as the cloud); a first activity ever needs none.
            --$freezes;
            $freezeUsed = true;
            $current = $this->current + 1;
        } else {
            $current = 1;
        }

        return new self($current, max($this->longest, $current), $day, $freezes, $freezeUsed, $this->lastClaimDate);
    }

    /**
     * The streak after a claim on a day: the claim day recorded and, for a weekly claim, the count back to 0.
     *
     * @param string $day    The claim's site day, `YYYY-MM-DD`.
     * @param bool   $weekly Whether the claim was the weekly one, which restarts the cycle.
     */
    public function claimed(string $day, bool $weekly): self
    {
        $current = $weekly ? 0 : $this->current;

        return new self($current, $this->longest, $this->lastActionDate, $this->freezes, false, $day);
    }

    /**
     * Whether this streak differs from another in what is stored.
     */
    public function differs(self $other): bool
    {
        return $this->current !== $other->current
            || $this->longest !== $other->longest
            || $this->lastActionDate !== $other->lastActionDate
            || $this->freezes !== $other->freezes
            || $this->lastClaimDate !== $other->lastClaimDate;
    }

    private function unchanged(): self
    {
        return new self(
            $this->current,
            $this->longest,
            $this->lastActionDate,
            $this->freezes,
            false,
            $this->lastClaimDate
        );
    }
}
