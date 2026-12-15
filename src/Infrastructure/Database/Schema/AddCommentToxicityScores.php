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
 * Migration 5: the toxicity scores of a comment (decision D25, specs/services.md §5.6, §5.7). `toxicity_score` is
 * the `toxicity` metric, which the original meant to keep as `toxicityScore` and never stored; `toxicity_scores`
 * holds the six normalized scores as a JSON object, for moderation queues. Both are local only (never exported)
 * and NULL when the comment was not scored: toxicity off, or the provider failed and the comment was accepted.
 *
 * Existing comments keep NULL: nothing scored them. Safe to run again: each column is added only when missing.
 */
final class AddCommentToxicityScores implements Migration
{
    /** The columns' definitions, as CurrentSchema lists them. */
    public const DEFINITIONS = [
        'toxicity_score double NULL DEFAULT NULL',
        'toxicity_scores text NULL',
    ];

    /**
     * @param wpdb          $db     Database access.
     * @param TableRegistry $tables Table names of the current site.
     */
    public function __construct(private wpdb $db, private TableRegistry $tables)
    {
    }

    public function version(): int
    {
        return 5;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $wpdb = $this->db;
        $table = $this->tables->name(TableRegistry::COMMENTS);

        if (!$this->hasColumn($table, 'toxicity_score')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query(
                $wpdb->prepare('ALTER TABLE %i ADD COLUMN toxicity_score double NULL DEFAULT NULL', $table)
            );
            $this->failOn($added, 'Adding quelora_comments.toxicity_score failed');
        }
        if (!$this->hasColumn($table, 'toxicity_scores')) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD COLUMN toxicity_scores text NULL', $table));
            $this->failOn($added, 'Adding quelora_comments.toxicity_scores failed');
        }
    }

    /**
     * Whether the table already has the column. SHOW COLUMNS also sees temporary tables, unlike information_schema.
     */
    private function hasColumn(string $table, string $column): bool
    {
        $wpdb = $this->db;
        $found = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like($column)));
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
