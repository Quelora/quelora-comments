<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Likes;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profile_likes` (specs/data-model.md §6.1): a profile likes a post or a comment.
 *
 * @immutable
 */
final class LikeRecord
{
    public const TYPE_POST = 'post';
    public const TYPE_COMMENT = 'comment';

    /** @var list<string> */
    public const TYPES = [self::TYPE_POST, self::TYPE_COMMENT];

    /**
     * @param string $id        `_id`.
     * @param string $profileId The liker.
     * @param string $fkId      `quelora_posts._id` or `quelora_comments._id` (never the post `entity`).
     * @param string $fkType    `post` or `comment`.
     * @param string $createdAt `datetime(3)`, UTC.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public string $fkId,
        public string $fkType,
        public string $createdAt
    ) {
        Guard::objectId($id);
        Guard::objectId($profileId);
        Guard::objectId($fkId);
        Guard::oneOf('fk_type', $fkType, self::TYPES);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'fk_id'),
            Row::string($row, 'fk_type'),
            Row::string($row, 'created_at')
        );
    }
}
