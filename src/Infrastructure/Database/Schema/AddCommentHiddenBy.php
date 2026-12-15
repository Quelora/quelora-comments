<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a migration of the plugin's own table.

/**
 * Migration 2: `quelora_comments.hidden_by`, who made an invisible comment invisible (decision D77).
 *
 * `visible = 0` alone does not tell an author's deletion from a moderator's hide, so a moderator's "unhide" could
 * bring back a comment its author deleted. The local-only column (never exported) holds `author` or `moderator`
 * while the comment is invisible and NULL while it is visible.
 *
 * Backfill: the rows that are already invisible get `author`. Nothing recorded before this migration tells the two
 * cases apart, and treating an unknown case as the author's deletion is the safe choice: such a comment can no longer
 * be shown again from the admin, whereas the opposite choice could publish a comment its author withdrew.
 *
 * Safe to run again: the column is added only when missing, and the backfill only touches invisible rows without
 * an origin.
 */
final class AddCommentHiddenBy implements Migration
{
    /** The column's definition, as CurrentSchema lists it. */
    public const DEFINITION = 'hidden_by varchar(9) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL';

    /**
     * @param wpdb          $db     Database access.
     * @param TableRegistry $tables Table names of the current site.
     */
    public function __construct(private wpdb $db, private TableRegistry $tables)
    {
    }

    public function version(): int
    {
        return 2;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $wpdb = $this->db;
        $table = $this->tables->name(TableRegistry::COMMENTS);

        if (!$this->hasColumn($table)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query(
                $wpdb->prepare(
                    'ALTER TABLE %i
                    ADD COLUMN hidden_by varchar(9) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL',
                    $table
                )
            );
            $this->failOn($added, 'Adding quelora_comments.hidden_by failed');
        }

        $backfilled = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET hidden_by = %s WHERE visible = 0 AND hidden_by IS NULL',
                $table,
                CommentRecord::HIDDEN_BY_AUTHOR
            )
        );
        $this->failOn($backfilled, 'Recording who removed the invisible comments failed');
    }

    /**
     * Whether the table already has the column. SHOW COLUMNS also sees temporary tables, unlike information_schema.
     */
    private function hasColumn(string $table): bool
    {
        $wpdb = $this->db;
        $found = $wpdb->get_results(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like('hidden_by'))
        );
        $this->failOn(is_array($found), 'Reading the columns of quelora_comments failed');

        return is_array($found) && [] !== $found;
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
