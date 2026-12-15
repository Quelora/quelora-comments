<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Reports;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; caching is the domain layer's choice.

/**
 * The Report aggregate: `quelora_reports` and its child table `quelora_report_entries` (the `reports[]` array),
 * written together (specs/data-model.md §7).
 */
final class ReportRepository extends Repository
{
    /**
     * Upper bound of `_id` for a first page: `~` sorts after every hex digit in ascii_bin.
     */
    private const AFTER_LAST_ID = '~';

    /**
     * @param wpdb              $db          WordPress database access.
     * @param TableRegistry     $tables      Table names of the current site.
     * @param Transaction       $transaction Transaction around the report and its entry.
     * @param Clock             $clock       Time source for stored dates.
     * @param ObjectIdGenerator $ids         Ids of new reports and entries.
     */
    public function __construct(
        wpdb $db,
        TableRegistry $tables,
        private Transaction $transaction,
        private Clock $clock,
        private ObjectIdGenerator $ids
    ) {
        parent::__construct($db, $tables);
    }

    /**
     * Adds a reporter's entry to the target's report, creating the report on the first entry (§7.3). A reporter who
     * already reported the target changes nothing (a brand-new report is not created either). A resolved report
     * stays resolved. Blocking the reported profile (`blockUser`) is the caller's second step, in the same
     * transaction when it wants both or neither.
     *
     * @return bool Whether an entry was added.
     * @throws DuplicateRow  When a concurrent request created the same report (`target`) or entry first.
     * @throws DatabaseError
     */
    public function submit(ReportSubmission $submission): bool
    {
        return $this->transaction->run(function () use ($submission): bool {
            $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
            $report = $this->findByTarget($submission->targetId, $submission->targetType, true);

            if (null === $report) {
                $reportId = $this->ids->generate();
                $this->insertRow(TableRegistry::REPORTS, [
                    '_id' => $reportId,
                    'target_id' => $submission->targetId,
                    'target_type' => $submission->targetType,
                    'reported_profile' => $submission->reportedProfile,
                    'context_id' => $submission->contextId,
                    'status' => ReportRecord::STATUS_PENDING,
                    'resolution_reason' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $reportId = $report->id;
                if ($this->hasEntryFrom($reportId, $submission->reporterId)) {
                    return false;
                }
                $this->touch($reportId, $now);
            }

            $this->insertEntry(new ReportEntryRecord(
                $this->ids->generate(),
                $reportId,
                $this->nextPosition($reportId),
                $submission->reporterId,
                $submission->reportType,
                $now,
                $submission->reason,
                $submission->source
            ));

            return true;
        });
    }

    /**
     * Stores one entry as given (import keeps sub-document ids and positions).
     *
     * @throws DuplicateRow  On `PRIMARY`, `report_reporter` (the profile already reported) or `report_position`.
     * @throws DatabaseError
     */
    public function insertEntry(ReportEntryRecord $entry): void
    {
        $this->insertRow(TableRegistry::REPORT_ENTRIES, [
            '_id' => $entry->id,
            'report_id' => $entry->reportId,
            'position' => $entry->position,
            'profile_id' => $entry->profileId,
            'report_type' => $entry->reportType,
            'reason' => $entry->reason,
            'source' => $entry->source,
            'created_at' => $entry->createdAt,
        ]);
    }

    /**
     * Removes one reporter's entry (personal-data erasure). A report left without entries is removed too: it exists
     * only through the entries that created it, and a moderator would see an empty report. Returns whether the entry
     * existed.
     *
     * @throws DatabaseError
     */
    public function removeEntry(ReportEntryRecord $entry): bool
    {
        return $this->transaction->run(function () use ($entry): bool {
            if (!$this->deleteById(TableRegistry::REPORT_ENTRIES, $entry->id)) {
                return false;
            }
            if (0 === $this->countEntries($entry->reportId)) {
                $this->deleteById(TableRegistry::REPORTS, $entry->reportId);
            }

            return true;
        });
    }

    /**
     * Stores one report row as given, without entries (import).
     *
     * @throws DuplicateRow  On `PRIMARY` or `target` (the target already has a report).
     * @throws DatabaseError
     */
    public function insert(ReportRecord $report): void
    {
        $this->insertRow(TableRegistry::REPORTS, [
            '_id' => $report->id,
            'target_id' => $report->targetId,
            'target_type' => $report->targetType,
            'reported_profile' => $report->reportedProfile,
            'context_id' => $report->contextId,
            'status' => $report->status,
            'resolution_reason' => $report->resolutionReason,
            'created_at' => $report->createdAt,
            'updated_at' => $report->updatedAt,
        ]);
    }

    /**
     * Moderator resolution: `status = resolved`, `resolution_reason` when given, `updated_at = now`.
     *
     * @param string|null $reason Kept unchanged when null.
     * @throws DatabaseError
     */
    public function resolve(string $id, ?string $reason): ?ReportRecord
    {
        $values = ['status' => ReportRecord::STATUS_RESOLVED];
        if (null !== $reason) {
            $values['resolution_reason'] = $reason;
        }
        // wpdb::update() checks each value against its column's charset; a plain query is checked against the
        // table's, which mixes ascii and utf8mb4 columns, so any non-ASCII reason was refused as invalid data.
        $values['updated_at'] = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        if (!$this->updateRow(TableRegistry::REPORTS, $id, $values)) {
            return null;
        }

        return $this->findById($id);
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?ReportRecord
    {
        $table = $this->table(TableRegistry::REPORTS);
        $wpdb = $this->db;
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, Guard::objectId($id)),
            ARRAY_A
        );
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ReportRecord::fromRow($row);
    }

    /**
     * The report of a comment or profile, if any.
     *
     * @param bool $forUpdate Lock the row (or the gap where it would be) until the transaction ends.
     * @throws DatabaseError
     */
    public function findByTarget(string $targetId, string $targetType, bool $forUpdate = false): ?ReportRecord
    {
        $table = $this->table(TableRegistry::REPORTS);
        $wpdb = $this->db;
        if ($forUpdate) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE target_id = %s AND target_type = %s FOR UPDATE',
                    $table,
                    Guard::objectId($targetId),
                    Guard::oneOf('target_type', $targetType, ReportRecord::TARGET_TYPES)
                ),
                ARRAY_A
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE target_id = %s AND target_type = %s',
                    $table,
                    Guard::objectId($targetId),
                    Guard::oneOf('target_type', $targetType, ReportRecord::TARGET_TYPES)
                ),
                ARRAY_A
            );
        }
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ReportRecord::fromRow($row);
    }

    /**
     * Entries of a report in array order, at most `$limit`.
     *
     * @return list<ReportEntryRecord>
     * @throws DatabaseError
     */
    public function entries(string $reportId, int $limit = self::MAX_PAGE): array
    {
        $table = $this->table(TableRegistry::REPORT_ENTRIES);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE report_id = %s ORDER BY position ASC LIMIT %d',
                $table,
                Guard::objectId($reportId),
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): ReportEntryRecord => ReportEntryRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * The virtual `report_count`: number of entries of a report.
     *
     * @throws DatabaseError
     */
    public function countEntries(string $reportId): int
    {
        $table = $this->table(TableRegistry::REPORT_ENTRIES);
        $wpdb = $this->db;
        $count = $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i WHERE report_id = %s', $table, Guard::objectId($reportId))
        );
        $this->failOn(true, $table, 'count rows of');

        return (int) $count;
    }

    /**
     * A page of reports, newest first by `_id`, optionally of one status.
     *
     * @param string|null $status   `pending`, `resolved`, or null for both.
     * @param string|null $beforeId `_id` of the last report of the previous page; null for the first page.
     * @return list<ReportRecord>
     * @throws DatabaseError
     */
    public function page(?string $status, ?string $beforeId, int $limit): array
    {
        $table = $this->table(TableRegistry::REPORTS);
        $cursor = null === $beforeId ? self::AFTER_LAST_ID : Guard::objectId($beforeId);
        $wpdb = $this->db;
        if (null === $status) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE _id < %s ORDER BY _id DESC LIMIT %d',
                    $table,
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE status = %s AND _id < %s ORDER BY _id DESC LIMIT %d',
                    $table,
                    Guard::oneOf('status', $status, ReportRecord::STATUSES),
                    $cursor,
                    self::limit($limit)
                ),
                ARRAY_A
            );
        }

        return array_map(
            static fn (array $row): ReportRecord => ReportRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * Whether the profile already has an entry in the report (the API validates a new entry only: a repeat report
     * is ignored before anything is checked, as the original saved nothing).
     *
     * @throws DatabaseError
     */
    public function hasEntryFrom(string $reportId, string $profileId): bool
    {
        $table = $this->table(TableRegistry::REPORT_ENTRIES);
        $wpdb = $this->db;
        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE report_id = %s AND profile_id = %s LIMIT 1',
                $table,
                $reportId,
                Guard::objectId($profileId)
            )
        );
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * Array index of the next entry. MAX + 1 rather than the spec's COUNT(*): both are equal while entries are only
     * appended, and MAX + 1 cannot collide with `report_position` if an entry is ever removed.
     *
     * @throws DatabaseError
     */
    private function nextPosition(string $reportId): int
    {
        $table = $this->table(TableRegistry::REPORT_ENTRIES);
        $wpdb = $this->db;
        $next = $wpdb->get_var(
            $wpdb->prepare('SELECT COALESCE(MAX(position) + 1, 0) FROM %i WHERE report_id = %s', $table, $reportId)
        );
        $this->failOn(true, $table, 'read from');

        return (int) $next;
    }

    /**
     * The `pre('save')` hook: every save refreshes `updated_at`.
     *
     * @throws DatabaseError
     */
    private function touch(string $reportId, string $now): void
    {
        $table = $this->table(TableRegistry::REPORTS);
        $wpdb = $this->db;
        $updated = $wpdb->query(
            $wpdb->prepare('UPDATE %i SET updated_at = %s WHERE _id = %s', $table, $now, $reportId)
        );
        $this->failOn($updated, $table, 'update');
    }
}
// phpcs:enable
