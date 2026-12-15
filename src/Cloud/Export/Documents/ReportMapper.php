<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportEntryRecord;

/**
 * `quelora_reports` (+ `quelora_report_entries` as `reports[]`) → `reports` (specs/data-model.md §7, §15.1). The
 * entries' `report_id` and `position` are local; `report_count` is a virtual.
 */
final class ReportMapper implements DocumentMapper
{
    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        return [
            '_id' => Json::oid(Row::text($row, '_id')),
            'target_id' => Json::oid(Row::text($row, 'target_id')),
            'target_type' => Row::text($row, 'target_type'),
            'reported_profile' => Json::oid(Row::text($row, 'reported_profile')),
            'context_id' => Json::oidOrNull(Row::nullable($row, 'context_id')),
            'reports' => array_map(
                static fn (array $entry): array => [
                    '_id' => Json::oid(Row::text($entry, '_id')),
                    'profile_id' => Json::oid(Row::text($entry, 'profile_id')),
                    // The cloud's enum has no `spamlinks` (decision D145): it travels as `spam`.
                    'report_type' => ReportEntryRecord::SPAM_LINKS === Row::text($entry, 'report_type')
                        ? 'spam'
                        : Row::text($entry, 'report_type'),
                    'reason' => Row::nullable($entry, 'reason'),
                    'source' => Row::nullable($entry, 'source'),
                    'created_at' => Json::date(Row::text($entry, 'created_at')),
                ],
                $children
            ),
            'status' => Row::text($row, 'status'),
            'resolution_reason' => Row::nullable($row, 'resolution_reason'),
            'created_at' => Json::date(Row::text($row, 'created_at')),
            'updated_at' => Json::date(Row::text($row, 'updated_at')),
        ];
    }
}
