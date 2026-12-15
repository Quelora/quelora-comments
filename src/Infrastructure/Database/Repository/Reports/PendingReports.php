<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Reports;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\Row;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; moderators need the current rows.

/**
 * The moderation queue (specs/admin-api.md M1): pending reports with their number of entries (`report_count`),
 * sorted by that number or by creation date, then newest first, and paged by offset as the original's
 * `skip`/`limit`.
 *
 * As in the original, a report is listed only while its post or its reported profile exists (the original kept
 * those that belonged to the moderator's tenant through either): a report about nothing left cannot be acted on.
 */
final class PendingReports extends Repository
{
    /** Sort by number of entries. */
    public const BY_COUNT = 'report_count';

    /** Sort by creation date. */
    public const BY_DATE = 'created_at';

    /** @var list<string> */
    public const SORTS = [self::BY_COUNT, self::BY_DATE];

    /**
     * Number of listed reports.
     *
     * @throws DatabaseError
     */
    public function count(): int
    {
        $table = $this->table(TableRegistry::REPORTS);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i r WHERE r.status = 'pending'
                AND (EXISTS (SELECT 1 FROM %i p WHERE p._id = r.context_id)
                    OR EXISTS (SELECT 1 FROM %i f WHERE f._id = r.reported_profile))",
                $table,
                $this->table(TableRegistry::POSTS),
                $this->table(TableRegistry::PROFILES)
            )
        );
        $this->failOn(true, $table, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of the listed reports with their number of entries.
     *
     * @param string $sort      One of SORTS; another value sorts by number of entries.
     * @param bool   $ascending Smallest or oldest first; ties are always newest `_id` first.
     * @return list<array{report: ReportRecord, count: int}>
     * @throws DatabaseError
     */
    public function page(string $sort, bool $ascending, int $offset, int $limit): array
    {
        $table = $this->table(TableRegistry::REPORTS);
        $column = in_array($sort, self::SORTS, true) ? $sort : self::BY_COUNT;
        $direction = $ascending ? 1 : 0;
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM (
                    SELECT r.*, (SELECT COUNT(*) FROM %i e WHERE e.report_id = r._id) AS report_count
                    FROM %i r WHERE r.status = 'pending'
                    AND (EXISTS (SELECT 1 FROM %i p WHERE p._id = r.context_id)
                        OR EXISTS (SELECT 1 FROM %i f WHERE f._id = r.reported_profile))
                ) listed
                ORDER BY CASE WHEN %d = 1 THEN %i END ASC, CASE WHEN %d = 0 THEN %i END DESC, _id DESC
                LIMIT %d OFFSET %d",
                $this->table(TableRegistry::REPORT_ENTRIES),
                $table,
                $this->table(TableRegistry::POSTS),
                $this->table(TableRegistry::PROFILES),
                $direction,
                $column,
                $direction,
                $column,
                self::limit($limit),
                max(0, $offset)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): array => [
                'report' => ReportRecord::fromRow($row),
                'count' => Row::int($row, 'report_count'),
            ],
            $this->allRows($rows, $table)
        );
    }

    /**
     * The entry types of each report, in entry order.
     *
     * @param list<string> $reportIds
     * @return array<string, list<string>> By report id; reports without entries are absent.
     * @throws DatabaseError
     */
    public function entryTypes(array $reportIds): array
    {
        $table = $this->table(TableRegistry::REPORT_ENTRIES);
        $types = [];
        foreach (array_chunk(array_values(array_unique($reportIds)), self::MAX_PAGE) as $chunk) {
            $chunk = array_map([Guard::class, 'objectId'], $chunk);
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT report_id, report_type FROM %i WHERE report_id IN ('
                    . implode(', ', array_fill(0, count($chunk), '%s'))
                    . ') ORDER BY report_id, position',
                    array_merge([$table], $chunk)
                ),
                ARRAY_A
            );
            foreach ($this->allRows($rows, $table) as $row) {
                $types[Row::string($row, 'report_id')][] = Row::string($row, 'report_type');
            }
        }

        return $types;
    }
}
// phpcs:enable
