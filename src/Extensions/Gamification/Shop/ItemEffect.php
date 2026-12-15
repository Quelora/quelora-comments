<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Shop;

/**
 * The enums of shop items (specs/gamification.md §3.9, §9): effects, types and categories, which effects act on
 * something locally, and the type each supported effect requires.
 */
final class ItemEffect
{
    public const PROFILE_FRAME = 'PROFILE_FRAME';
    public const CHAR_LIMIT_INCREASE = 'CHAR_LIMIT_INCREASE';
    public const NICKNAME_COLOR = 'NICKNAME_COLOR';
    public const UNLOCK_MEDIA_GIF = 'UNLOCK_MEDIA_GIF';
    public const STREAK_FREEZE = 'STREAK_FREEZE';
    public const POST_BOOST = 'POST_BOOST';
    public const GHOST_MODE = 'GHOST_MODE';

    public const PERMANENT = 'PERMANENT';
    public const CONSUMABLE = 'CONSUMABLE';

    /** Every effect of the cloud's enum, in its order. */
    public const ALL = [
        self::CHAR_LIMIT_INCREASE,
        self::UNLOCK_MEDIA_GIF,
        self::PROFILE_FRAME,
        self::NICKNAME_COLOR,
        self::STREAK_FREEZE,
        self::POST_BOOST,
        self::GHOST_MODE,
    ];

    /** Effects that act on something locally (§9); the others are stored inactive and never sold. */
    public const SUPPORTED = [
        self::CHAR_LIMIT_INCREASE,
        self::UNLOCK_MEDIA_GIF,
        self::PROFILE_FRAME,
        self::NICKNAME_COLOR,
        self::STREAK_FREEZE,
    ];

    public const TYPES = [self::PERMANENT, self::CONSUMABLE];

    public const CATEGORIES = ['UTILITY', 'COSMETIC', 'SOCIAL'];

    /** The type each supported effect requires (§6.11): wearable effects are permanent, a freeze is used up. */
    private const REQUIRED_TYPE = [
        self::PROFILE_FRAME => self::PERMANENT,
        self::NICKNAME_COLOR => self::PERMANENT,
        self::UNLOCK_MEDIA_GIF => self::PERMANENT,
        self::CHAR_LIMIT_INCREASE => self::PERMANENT,
        self::STREAK_FREEZE => self::CONSUMABLE,
    ];

    /**
     * Whether the effect acts on something locally.
     */
    public static function isSupported(string $effect): bool
    {
        return in_array($effect, self::SUPPORTED, true);
    }

    /**
     * The type an effect requires; null when either is accepted (the unsupported effects, stored as given).
     */
    public static function requiredType(string $effect): ?string
    {
        return self::REQUIRED_TYPE[$effect] ?? null;
    }

    /**
     * Whether owning one more of an item adds to the one owned (a length increase stacks, G23) rather than being
     * refused: permanent items are owned once, except that one.
     */
    public static function stacks(string $effect, string $type): bool
    {
        return self::CONSUMABLE === $type || self::CHAR_LIMIT_INCREASE === $effect;
    }
}
