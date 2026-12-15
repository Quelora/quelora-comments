<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Activities;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_activities` (specs/data-model.md §8.1): a feed and notification item. Which events write one
 * and with what values (§8.3) is the notifications domain's decision; this record only enforces the enums.
 *
 * @immutable
 */
final class ActivityRecord
{
    /**
     * `action_type` values: the original enum plus `mention`, which decision D7 adds (the widget renders it).
     *
     * @var list<string>
     */
    public const ACTION_TYPES = [
        'like',
        'comment',
        'reply',
        'share',
        'follower',
        'follower-request',
        'follow-approval',
        'mention',
    ];

    /** @var list<string> */
    public const TARGET_TYPES = ['post', 'comment', 'reply', 'profile', 'like'];

    /**
     * @param string      $id              `_id`.
     * @param string      $author          Actor's `author`.
     * @param string      $targetProfileId Whose feed or notifications the row belongs to.
     * @param string      $profileId       Actor's profile.
     * @param string      $authorUsername  Actor's `name` at the time.
     * @param string      $actionType      One of ACTION_TYPES.
     * @param string      $createdAt       `datetime(3)`, UTC.
     * @param string|null $picture         Actor's picture at the time.
     * @param string|null $targetType      `target.type`, one of TARGET_TYPES.
     */
    public function __construct(
        public string $id,
        public string $author,
        public string $targetProfileId,
        public string $profileId,
        public string $authorUsername,
        public string $actionType,
        public string $createdAt,
        public ?string $picture = null,
        public ?string $targetType = null,
        public ?string $targetId = null,
        public ?string $targetPreview = null,
        public ?string $targetAuthor = null,
        public ?string $referencesProfileId = null,
        public ?string $referencesReplyId = null,
        public ?string $referencesCommentId = null,
        public ?string $referencesEntity = null
    ) {
        Guard::objectId($id);
        Guard::objectId($targetProfileId);
        Guard::objectId($profileId);
        Guard::oneOf('action_type', $actionType, self::ACTION_TYPES);
        Guard::nullableOneOf('target_type', $targetType, self::TARGET_TYPES);
        Guard::nullableObjectId($targetId);
        Guard::nullableObjectId($referencesProfileId);
        Guard::nullableObjectId($referencesReplyId);
        Guard::nullableObjectId($referencesCommentId);
        Guard::nullableObjectId($referencesEntity);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Row::string($row, '_id'),
            author: Row::string($row, 'author'),
            targetProfileId: Row::string($row, 'target_profile_id'),
            profileId: Row::string($row, 'profile_id'),
            authorUsername: Row::string($row, 'author_username'),
            actionType: Row::string($row, 'action_type'),
            createdAt: Row::string($row, 'created_at'),
            picture: Row::nullableString($row, 'picture'),
            targetType: Row::nullableString($row, 'target_type'),
            targetId: Row::nullableString($row, 'target_id'),
            targetPreview: Row::nullableString($row, 'target_preview'),
            targetAuthor: Row::nullableString($row, 'target_author'),
            referencesProfileId: Row::nullableString($row, 'references_profileId'),
            referencesReplyId: Row::nullableString($row, 'references_replyId'),
            referencesCommentId: Row::nullableString($row, 'references_commentId'),
            referencesEntity: Row::nullableString($row, 'references_entity')
        );
    }
}
