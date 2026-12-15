<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

/**
 * The action types of rules, quests and ledger sources (specs/gamification.md §3.5, §4.1).
 *
 * All 17 values of the cloud's rule enum are stored and answered; only the supported ones have a source in a comments
 * plugin and earn anything. POST_BOOKMARKED is an event the engine records for streaks and quests, never a rule type.
 */
final class ActionType
{
    public const COMMENT_CREATED = 'COMMENT_CREATED';
    public const POST_CREATED = 'POST_CREATED';
    public const REPLY_CREATED = 'REPLY_CREATED';
    public const MEDIA_UPLOADED = 'MEDIA_UPLOADED';
    public const LIKE_RECEIVED = 'LIKE_RECEIVED';
    public const LIKE_GIVEN = 'LIKE_GIVEN';
    public const POST_SHARED = 'POST_SHARED';
    public const USER_MENTIONED = 'USER_MENTIONED';
    public const DAILY_LOGIN = 'DAILY_LOGIN';
    public const PROFILE_COMPLETED = 'PROFILE_COMPLETED';
    public const ACCOUNT_VERIFIED = 'ACCOUNT_VERIFIED';
    public const STREAK_BONUS = 'STREAK_BONUS';
    public const POST_FEATURED = 'POST_FEATURED';
    public const REPORT_APPROVED = 'REPORT_APPROVED';
    public const QUEST_COMPLETED = 'QUEST_COMPLETED';
    public const SURVEY_VOTED = 'SURVEY_VOTED';
    public const VIDEO_WATCHED = 'VIDEO_WATCHED';

    /** A recorded event that no rule rewards: streaks and quests only. */
    public const POST_BOOKMARKED = 'POST_BOOKMARKED';

    /** The rule enum, in the cloud's order (the admin rules list answers it in this order). */
    public const RULE_TYPES = [
        self::COMMENT_CREATED,
        self::POST_CREATED,
        self::REPLY_CREATED,
        self::MEDIA_UPLOADED,
        self::LIKE_RECEIVED,
        self::LIKE_GIVEN,
        self::POST_SHARED,
        self::USER_MENTIONED,
        self::DAILY_LOGIN,
        self::PROFILE_COMPLETED,
        self::ACCOUNT_VERIFIED,
        self::STREAK_BONUS,
        self::POST_FEATURED,
        self::REPORT_APPROVED,
        self::QUEST_COMPLETED,
        self::SURVEY_VOTED,
        self::VIDEO_WATCHED,
    ];

    /** Rule types that earn locally; the others are stored and inert. */
    public const SUPPORTED = [
        self::COMMENT_CREATED,
        self::REPLY_CREATED,
        self::LIKE_RECEIVED,
        self::LIKE_GIVEN,
        self::POST_SHARED,
        self::USER_MENTIONED,
        self::STREAK_BONUS,
    ];

    /**
     * The member's own actions: a grant of one makes the day an activity day of the streak, paid or not (§4.8).
     * Received likes do not count.
     */
    public const OWN_ACTIONS = [
        self::COMMENT_CREATED,
        self::REPLY_CREATED,
        self::LIKE_GIVEN,
        self::POST_SHARED,
        self::USER_MENTIONED,
        self::POST_BOOKMARKED,
    ];

    /**
     * Whether a rule of this type earns anything locally.
     */
    public static function isSupported(string $type): bool
    {
        return in_array($type, self::SUPPORTED, true);
    }

    /**
     * Whether a grant of this type is the member's own action, for the streak.
     */
    public static function isOwnAction(string $type): bool
    {
        return in_array($type, self::OWN_ACTIONS, true);
    }
}
