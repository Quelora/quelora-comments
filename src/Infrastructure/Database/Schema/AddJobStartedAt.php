<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a migration of the plugin's own table.

/**
 * Migration 4: `quelora_jobs.started_at`, when the runner last claimed a job, with an index. The jobs screen's
 * execution log (specs/admin-api.md J1 `lastLog`, J2) shows when each run started, when it ended and how long it
 * took, newest first; the claim used to set `updated_at` only, which the end of the run overwrites.
 *
 * Jobs that ran before this migration keep a NULL start: nothing recorded it. Safe to run again: the column and the
 * index are added only when missing.
 */
final class AddJobStartedAt implements Migration
{
    /** The column's definition, as CurrentSchema lists it. */
    public const DEFINITION = 'started_at datetime(3) NULL DEFAULT NULL';

    /** The index's definition, as CurrentSchema lists it. */
    public const KEY = 'KEY started_at (started_at)';

    /**
     * @param wpdb          $db     Database access.
     * @param TableRegistry $tables Table names of the current site.
     */
    public function __construct(private wpdb $db, private TableRegistry $tables)
    {
    }

    public function version(): int
    {
        return 4;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $wpdb = $this->db;
        $table = $this->tables->name(TableRegistry::JOBS);

        $columns = $wpdb->get_results(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like('started_at'))
        );
        $this->failOn(is_array($columns), 'Reading the columns of quelora_jobs failed');
        if ([] === $columns) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query(
                $wpdb->prepare('ALTER TABLE %i ADD COLUMN started_at datetime(3) NULL DEFAULT NULL', $table)
            );
            $this->failOn($added, 'Adding quelora_jobs.started_at failed');
        }

        $keys = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'started_at'));
        $this->failOn(is_array($keys), 'Reading the indexes of quelora_jobs failed');
        if ([] === $keys) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $indexed = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY started_at (started_at)', $table));
            $this->failOn($indexed, 'Adding the started_at index of quelora_jobs failed');
        }
    }

    /**
     * @throws DatabaseError When the statement failed.
     */
    private function failOn(int|bool|null $result, string $what): void
    {
        if (false === $result || '' !== $this->db->last_error) {
            $message = sprintf('%1$s: %2$s', $what, $this->db->last_error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged and shown escaped.
            throw new DatabaseError($message);
        }
    }
}
// phpcs:enable
