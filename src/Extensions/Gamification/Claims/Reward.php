<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Claims;

/**
 * What a claim paid.
 *
 * @immutable
 */
final class Reward
{
    public function __construct(public int $coins, public int $xp)
    {
    }
}
