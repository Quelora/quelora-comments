<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Claims;

use RuntimeException;

/**
 * A claim that cannot be paid (specs/gamification.md §5.4). The message is the cloud's text, answered to the member
 * as it is; the claim's transaction rolls back and nothing is written.
 */
final class ClaimRefused extends RuntimeException
{
    public const NO_PROFILE = 'Profile not found';
    public const NO_STREAK = 'No streak action recorded recently';
    public const STREAK_CLAIMED = 'Streak already claimed today';
    public const STREAK_DISABLED = 'Streak rewards are disabled';
    public const NO_QUEST = 'Quest definition not found';
    public const NO_PROGRESS = 'Quest progress not found';
    public const QUEST_CLAIMED = 'Quest already claimed';
    public const NOT_COMPLETED = 'Quest not completed';
    public const INVALID_TYPE = 'Invalid claim type';

    public static function noProfile(): self
    {
        return new self(self::NO_PROFILE);
    }

    public static function noStreak(): self
    {
        return new self(self::NO_STREAK);
    }

    public static function streakClaimed(): self
    {
        return new self(self::STREAK_CLAIMED);
    }

    public static function streakDisabled(): self
    {
        return new self(self::STREAK_DISABLED);
    }

    public static function noQuest(): self
    {
        return new self(self::NO_QUEST);
    }

    public static function noProgress(): self
    {
        return new self(self::NO_PROGRESS);
    }

    public static function questClaimed(): self
    {
        return new self(self::QUEST_CLAIMED);
    }

    public static function notCompleted(): self
    {
        return new self(self::NOT_COMPLETED);
    }

    public static function invalidType(): self
    {
        return new self(self::INVALID_TYPE);
    }
}
