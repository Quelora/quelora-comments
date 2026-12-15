<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Follows;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profile_followers` (specs/data-model.md §14): `followerId` follows `profileId`. The same row is
 * the original's `ProfileFollower` and `ProfileFollowing` documents, so its `_id` is the `rel_id` of both lists.
 *
 * @immutable
 */
final class FollowRecord
{
    /**
     * @param string $id         `_id`.
     * @param string $profileId  Who is followed.
     * @param string $followerId Who follows.
     * @param string $createdAt  `datetime(3)`, UTC.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public string $followerId,
        public string $createdAt
    ) {
        Guard::objectId($id);
        Guard::objectId($profileId);
        Guard::objectId($followerId);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'follower_id'),
            Row::string($row, 'created_at')
        );
    }
}
