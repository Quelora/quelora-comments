<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * An active rule as the engine applies it (specs/gamification.md §3.5, §4.5): what one action of its type earns and
 * how many paid actions a member may have in a site day (0: no cap).
 *
 * @immutable
 */
final class Rule
{
    public function __construct(
        public string $actionType,
        public int $xpReward,
        public int $coinReward,
        public int $dailyLimit
    ) {
    }

    /**
     * Whether it pays anything: a rule with both rewards 0 writes no ledger row.
     */
    public function pays(): bool
    {
        return 0 !== $this->xpReward || 0 !== $this->coinReward;
    }
}
