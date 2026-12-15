<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Reports;

use Quelora\Comments\Infrastructure\Database\Repository\Guard;

/**
 * A report as the API receives it (`reportComment`, `reportMember`; specs/data-model.md §7.3), already resolved to
 * ids and with the API's defaults applied (`reason || 'other'`, `observation || null`).
 *
 * @immutable
 */
final class ReportSubmission
{
    /**
     * @param string      $targetId        Reported comment or profile.
     * @param string      $targetType      `comment` or `profile`.
     * @param string      $reportedProfile The accused profile.
     * @param string|null $contextId       The comment's post; null for profile reports.
     * @param string      $reporterId      The reporting profile.
     * @param string      $reportType      Entry `report_type`.
     * @param string|null $reason          Entry `reason` (the observation).
     * @param string|null $source          Entry `source`.
     */
    public function __construct(
        public string $targetId,
        public string $targetType,
        public string $reportedProfile,
        public ?string $contextId,
        public string $reporterId,
        public string $reportType = 'other',
        public ?string $reason = null,
        public ?string $source = null
    ) {
        Guard::objectId($targetId);
        Guard::oneOf('target_type', $targetType, ReportRecord::TARGET_TYPES);
        Guard::objectId($reportedProfile);
        Guard::nullableObjectId($contextId);
        Guard::objectId($reporterId);
        Guard::oneOf('report_type', $reportType, ReportEntryRecord::TYPES);
    }
}
