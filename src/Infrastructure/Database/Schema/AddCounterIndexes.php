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
 * Migration 12: an index on the comment counters of the posts (`quelora_posts.commentCount`) and of the profiles
 * (`quelora_profiles.commentsCount`), for the WordPress blocks' "all time" lists (task 11.2, specs/blocks.md §8):
 * the most commented posts and the top commenters read the first rows of these indexes, newest `_id` first on ties
 * (InnoDB keeps the primary key in every secondary index), instead of sorting the whole table.
 *
 * Safe to run again: an index is added only when the table has none of that name.
 */
final class AddCounterIndexes implements Migration
{
    /**
     * The index of each table, by base table name, as CurrentSchema lists them.
     */
    public const DEFINITIONS = [
        TableRegistry::POSTS => 'KEY commentCount (commentCount)',
        TableRegistry::PROFILES => 'KEY commentsCount (commentsCount)',
    ];

    /**
     * The indexed column of each table, which is also the index's name.
     */
    private const COLUMNS = [
        TableRegistry::POSTS => 'commentCount',
        TableRegistry::PROFILES => 'commentsCount',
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
        return 12;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $wpdb = $this->db;
        foreach (self::COLUMNS as $base => $column) {
            $table = $this->tables->name($base);
            $found = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, $column));
            $this->failOn(is_array($found), sprintf('Reading the indexes of %s failed', $base));
            if (is_array($found) && [] !== $found) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $added = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY %i (%i)', $table, $column, $column));
            $this->failOn($added, sprintf('Adding the %1$s index of %2$s failed', $column, $base));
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
