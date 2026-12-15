<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Schema;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a migration of the extension's own table.

/**
 * The gamification extension's migration 2 (task 7.9, specs/gamification.md §3.11, §11.4): an index on the event
 * queue's `profile_id`, so the personal data eraser removes a member's queued events without reading the whole queue
 * (processed events are kept 400 days).
 *
 * Safe to run again: the index is added only when the table has none of that name. A table created since this
 * migration exists already has it (CreateGamificationTables), so the `ALTER TABLE`, which commits any open
 * transaction even on a temporary table, runs only on the tables of an earlier version.
 */
final class AddEventProfileKey implements Migration
{
    /** The index this migration adds. */
    public const DEFINITION = 'KEY profile (profile_id)';

    public function __construct(private wpdb $db)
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
        $table = (new GamificationTables($wpdb->prefix))->name(GamificationTables::EVENTS);
        $found = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'profile'));
        $this->failOn(is_array($found), 'Reading the indexes of the gamification events failed');
        if (is_array($found) && [] !== $found) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
        $added = $wpdb->query($wpdb->prepare('ALTER TABLE %i ADD KEY profile (profile_id)', $table));
        $this->failOn($added, 'Adding the profile index of the gamification events failed');
    }

    /**
     * @throws DatabaseError When the statement failed.
     */
    private function failOn(int|bool|null $result, string $what): void
    {
        if (false === $result || '' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged.
            throw new DatabaseError(sprintf('%1$s: %2$s', $what, $this->db->last_error));
        }
    }
}
// phpcs:enable
