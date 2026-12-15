<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * A level as the engine needs it (specs/gamification.md §3.4): its id, its name for the promotion row, and the XP
 * that reaches it.
 *
 * @immutable
 */
final class Level
{
    public function __construct(public string $id, public string $name, public int $minPoints)
    {
    }
}
