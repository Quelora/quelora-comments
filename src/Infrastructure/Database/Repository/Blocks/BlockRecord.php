<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Blocks;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profile_blocks` (specs/data-model.md §6.4): a profile blocked another.
 *
 * @immutable
 */
final class BlockRecord
{
    /** @var list<string> */
    public const REASONS = ['spam', 'harassment', 'inappropriate', 'other'];

    /**
     * @param string $id            `_id`.
     * @param string $blockerId     Who blocks.
     * @param string $blockedId     Who is blocked.
     * @param string $blockedAuthor Copy of the blocked profile's `author`.
     * @param string $createdAt     `datetime(3)`, UTC.
     * @param string $reason        The API never sets it: `other`.
     */
    public function __construct(
        public string $id,
        public string $blockerId,
        public string $blockedId,
        public string $blockedAuthor,
        public string $createdAt,
        public string $reason = 'other'
    ) {
        Guard::objectId($id);
        Guard::objectId($blockerId);
        Guard::objectId($blockedId);
        Guard::oneOf('reason', $reason, self::REASONS);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'blocker_id'),
            Row::string($row, 'blocked_id'),
            Row::string($row, 'blocked_author'),
            Row::string($row, 'created_at'),
            Row::string($row, 'reason')
        );
    }
}
