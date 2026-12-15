<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Reports;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_reports` (specs/data-model.md §7.1): the report aggregate of one comment or profile.
 *
 * @immutable
 */
final class ReportRecord
{
    public const TARGET_COMMENT = 'comment';
    public const TARGET_PROFILE = 'profile';

    /** @var list<string> */
    public const TARGET_TYPES = [self::TARGET_COMMENT, self::TARGET_PROFILE];

    public const STATUS_PENDING = 'pending';
    public const STATUS_RESOLVED = 'resolved';

    /** @var list<string> */
    public const STATUSES = [self::STATUS_PENDING, self::STATUS_RESOLVED];

    /**
     * @param string      $id              `_id`.
     * @param string      $targetId        `quelora_comments._id` or `quelora_profiles._id`.
     * @param string      $targetType      `comment` or `profile`.
     * @param string      $reportedProfile The accused profile.
     * @param string      $createdAt       `datetime(3)`, UTC.
     * @param string      $updatedAt       `datetime(3)`, UTC; refreshed on every save.
     * @param string|null $contextId       The comment's post; NULL for profile reports.
     */
    public function __construct(
        public string $id,
        public string $targetId,
        public string $targetType,
        public string $reportedProfile,
        public string $createdAt,
        public string $updatedAt,
        public ?string $contextId = null,
        public string $status = self::STATUS_PENDING,
        public ?string $resolutionReason = null
    ) {
        Guard::objectId($id);
        Guard::objectId($targetId);
        Guard::oneOf('target_type', $targetType, self::TARGET_TYPES);
        Guard::objectId($reportedProfile);
        Guard::nullableObjectId($contextId);
        Guard::oneOf('status', $status, self::STATUSES);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Row::string($row, '_id'),
            targetId: Row::string($row, 'target_id'),
            targetType: Row::string($row, 'target_type'),
            reportedProfile: Row::string($row, 'reported_profile'),
            createdAt: Row::string($row, 'created_at'),
            updatedAt: Row::string($row, 'updated_at'),
            contextId: Row::nullableString($row, 'context_id'),
            status: Row::string($row, 'status'),
            resolutionReason: Row::nullableString($row, 'resolution_reason')
        );
    }
}
