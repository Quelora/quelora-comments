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

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a migration of the plugin's own tables.

/**
 * Migration 3: an index on `created_at` of the posts, likes and shares tables, for the admin statistics (specs/
 * admin-api.md T1–T3). The dashboard counts the posts created in a date range and the likes and shares made in it,
 * hour by hour; without these indexes each request would read the whole table. Comments already have one
 * (`quelora_comments.created_at`).
 *
 * Safe to run again: an index is added only when the table has none of that name.
 */
final class AddStatsIndexes implements Migration
{
    /** The index this migration adds, as CurrentSchema lists it. */
    public const DEFINITION = 'KEY created_at (created_at)';

    /** The tables that receive it. */
    public const TABLES = [TableRegistry::POSTS, TableRegistry::PROFILE_LIKES, TableRegistry::PROFILE_SHARES];

    /**
     * @param wpdb          $db     Database access.
     * @param TableRegistry $tables Table names of the current site.
     */
    public function __construct(private wpdb $db, private TableRegistry $tables)
    {
    }

    public function version(): int
    {
        return 3;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $wpdb = $this->db;
        foreach (self::TABLES as $base) {
            $table = $this->tables->name($base);
            if ($this->hasIndex($table)) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY created_at (created_at)', $table));
            $this->failOn($added, sprintf('Adding the created_at index of %s failed', $base));
        }
    }

    /**
     * Whether the table already has an index named `created_at`.
     *
     * @throws DatabaseError When the indexes cannot be read.
     */
    private function hasIndex(string $table): bool
    {
        $wpdb = $this->db;
        $found = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'created_at'));
        $this->failOn(is_array($found), sprintf('Reading the indexes of %s failed', $table));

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
