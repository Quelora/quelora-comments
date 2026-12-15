<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Shares;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_profile_shares` (specs/data-model.md §6.3): a profile shared a post; every share click is a row.
 *
 * @immutable
 */
final class ShareRecord
{
    /**
     * @param string $id        `_id`.
     * @param string $profileId Who shared.
     * @param string $postId    `quelora_posts._id`.
     * @param string $createdAt `datetime(3)`, UTC.
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public string $postId,
        public string $createdAt
    ) {
        Guard::objectId($id);
        Guard::objectId($profileId);
        Guard::objectId($postId);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'post_id'),
            Row::string($row, 'created_at')
        );
    }
}
