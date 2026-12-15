<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Follows;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profile_follow_requests` (specs/data-model.md §14): `profileId` asked to follow `targetId`,
 * whose `followerApproval` is on. Answered requests keep their status and `respondedAt`; a cancelled one is deleted.
 *
 * @immutable
 */
final class FollowRequestRecord
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';

    /** @var list<string> */
    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED];

    /**
     * @param string      $id          `_id`.
     * @param string      $profileId   Who asks to follow.
     * @param string      $targetId    Who is asked.
     * @param string      $status      One of STATUSES.
     * @param string      $createdAt   `datetime(3)`, UTC.
     * @param string|null $respondedAt When the target answered.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public string $targetId,
        public string $status,
        public string $createdAt,
        public ?string $respondedAt = null
    ) {
        Guard::objectId($id);
        Guard::objectId($profileId);
        Guard::objectId($targetId);
        Guard::oneOf('status', $status, self::STATUSES);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'target_id'),
            Row::string($row, 'status'),
            Row::string($row, 'created_at'),
            Row::nullableString($row, 'responded_at')
        );
    }
}
