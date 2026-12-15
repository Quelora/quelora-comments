<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * The site's levels by threshold (specs/gamification.md §4.6): a member's level is the one with the highest
 * `minPoints` at or below their XP, none below every level. Read routes show the lowest level to a member who has
 * none, so reaching it is not a promotion.
 *
 * @immutable
 */
final class LevelLadder
{
    /** @var list<Level> By `minPoints`, ascending. */
    private array $levels;

    /**
     * @param list<Level> $levels In any order.
     */
    public function __construct(array $levels)
    {
        usort($levels, static fn (Level $a, Level $b): int => $a->minPoints <=> $b->minPoints);
        $this->levels = $levels;
    }

    /**
     * The level of this much XP; null below every level or without levels.
     */
    public function levelFor(int $points): ?Level
    {
        $found = null;
        foreach ($this->levels as $level) {
            if ($level->minPoints > $points) {
                break;
            }
            $found = $level;
        }

        return $found;
    }

    /**
     * The level with this id; null for none or a level that no longer exists.
     */
    public function byId(?string $id): ?Level
    {
        foreach ($this->levels as $level) {
            if ($level->id === $id) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The lowest level, which members without one are shown.
     */
    public function lowest(): ?Level
    {
        return $this->levels[0] ?? null;
    }

    /**
     * Whether going from the stored level to a new one is a promotion: a higher threshold than the old level, or
     * than the lowest level for a member who had none. A stored level that no longer exists is not compared (the
     * relevel job settles it), so it never logs one.
     *
     * @param string|null $from The stored `currentLevel`.
     */
    public function isPromotion(?string $from, ?Level $to): bool
    {
        if (null === $to) {
            return false;
        }
        $old = null === $from ? $this->lowest() : $this->byId($from);
        if (null === $old) {
            return false;
        }

        return $to->minPoints > $old->minPoints;
    }

    /**
     * The levels, by threshold.
     *
     * @return list<Level>
     */
    public function all(): array
    {
        return $this->levels;
    }
}
