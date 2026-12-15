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
 * Migration 11: Web Push (decision D141).
 *
 * 1. `quelora_push_subscriptions`: the browser push subscriptions of members, one row per push endpoint (the unique
 *    `endpoint_hash`, the SHA-256 of the endpoint: a browser subscribed by a second member moves to that member).
 *    `subscription_id` is the widget's own id of the subscription, which unsubscribing names; the keys are kept as
 *    the base64url the push message encryption needs. Local only, like the cloud's `pushSubscriptions` they are
 *    never exported: they work only with the site's VAPID keys.
 * 2. Push is opt-in (D141): `settings_notifications_push` now defaults to 0, and every profile without a subscription
 *    has it set to 0. Until now it meant nothing (the widget hid its switch), so a member who never asked for push
 *    is not offered it at the next session: they turn it on from the widget's switch.
 *
 * Safe to run again: dbDelta() compares an existing table, the default is set again, and the update spares the
 * members who subscribed since.
 */
final class CreatePushSubscriptions implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_push_subscriptions';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_push_subscriptions (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  subscription_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  endpoint varchar(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  endpoint_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  p256dh varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  auth varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  platform varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'web\',
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY endpoint_hash (endpoint_hash),
  KEY profile_subscription (profile_id,subscription_id)
) ENGINE=InnoDB {charset_collate};';

    /** The push setting's column in the profiles statement before and after this migration. */
    public const PUSH_COLUMN_BEFORE = 'settings_notifications_push tinyint(1) NOT NULL DEFAULT 1';

    public const PUSH_COLUMN_AFTER = 'settings_notifications_push tinyint(1) NOT NULL DEFAULT 0';

    /**
     * @param SchemaInstaller $installer Creates the table.
     * @param wpdb            $db        Database access.
     * @param TableRegistry   $tables    Table names of the current site.
     */
    public function __construct(private SchemaInstaller $installer, private wpdb $db, private TableRegistry $tables)
    {
    }

    public function version(): int
    {
        return 11;
    }

    /**
     * @throws DatabaseError When a statement fails.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);

        $wpdb = $this->db;
        $profiles = $this->tables->name(TableRegistry::PROFILES);
        if ('0' !== $this->pushDefault($profiles)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- the migration's purpose.
            $altered = $wpdb->query(
                $wpdb->prepare('ALTER TABLE %i ALTER COLUMN settings_notifications_push SET DEFAULT 0', $profiles)
            );
            $this->failOn($altered, 'Making push opt-in failed');
        }
        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i AS p SET p.settings_notifications_push = 0
                WHERE p.settings_notifications_push = 1
                AND NOT EXISTS (SELECT 1 FROM %i AS s WHERE s.profile_id = p._id)',
                $profiles,
                $this->tables->name(TableRegistry::PUSH_SUBSCRIPTIONS)
            )
        );
        $this->failOn($updated, 'Turning push off for members without a subscription failed');
    }

    /**
     * The push column's default as MySQL reports it. SHOW COLUMNS also sees temporary tables, unlike
     * information_schema, and a schema change only when needed keeps a second run from committing a transaction.
     *
     * @throws DatabaseError When the statement failed.
     */
    private function pushDefault(string $profiles): ?string
    {
        $wpdb = $this->db;
        $columns = $wpdb->get_results(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $profiles, 'settings_notifications_push'),
            ARRAY_A
        );
        $this->failOn(is_array($columns), 'Reading the columns of quelora_profiles failed');
        $default = is_array($columns) && isset($columns[0]['Default']) ? $columns[0]['Default'] : null;

        return is_scalar($default) ? (string) $default : null;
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
