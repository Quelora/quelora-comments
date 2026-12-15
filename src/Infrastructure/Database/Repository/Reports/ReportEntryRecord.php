<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Reports;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Row;

/**
 * One row of `quelora_report_entries` (specs/data-model.md §7.2): one reporter's entry in a report's `reports[]`.
 *
 * @immutable
 */
final class ReportEntryRecord
{
    /** @var list<string> */
    public const TYPES = ['spam', 'abuse', 'offensive', 'political', 'other', self::SPAM_LINKS];

    /**
     * Spam links in a member's profile (decision D145): member reports only; the cloud's enum lacks it, so the cloud
     * export sends it as `spam` (plan specs/social-accounts.md §8). It fits the column's `varchar(9)`.
     */
    public const SPAM_LINKS = 'spamlinks';

    /**
     * The types a comment report accepts: the original's.
     */
    public const COMMENT_TYPES = ['spam', 'abuse', 'offensive', 'political', 'other'];

    /**
     * @param string      $id         Sub-document `_id`.
     * @param string      $reportId   Parent `quelora_reports._id` (local column).
     * @param int         $position   0-based index in `reports[]` (local column).
     * @param string      $profileId  The reporter.
     * @param string      $reportType One of TYPES.
     * @param string      $createdAt  `datetime(3)`, UTC.
     * @param string|null $reason     The reporter's observation.
     * @param string|null $source     For example `community`.
     */
    public function __construct(
        public string $id,
        public string $reportId,
        public int $position,
        public string $profileId,
        public string $reportType,
        public string $createdAt,
        public ?string $reason = null,
        public ?string $source = null
    ) {
        Guard::objectId($id);
        Guard::objectId($reportId);
        Guard::objectId($profileId);
        Guard::oneOf('report_type', $reportType, self::TYPES);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, '_id'),
            Row::string($row, 'report_id'),
            Row::int($row, 'position'),
            Row::string($row, 'profile_id'),
            Row::string($row, 'report_type'),
            Row::string($row, 'created_at'),
            Row::nullableString($row, 'reason'),
            Row::nullableString($row, 'source')
        );
    }
}
