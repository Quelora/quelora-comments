<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreatePushSubscriptions;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 11 (decision D141): the push subscriptions table is the last migration, one row per endpoint, and push
 * becomes opt-in: the profiles column defaults to 0 and members without a subscription have it off. Running it again
 * changes nothing.
 */
final class CreatePushSubscriptionsTest extends WP_UnitTestCase
{
    public function test_the_table_is_migration_11(): void
    {
        global $wpdb;
        $migrations = Migrations::all($wpdb);
        $last = $migrations[10];

        $this->assertInstanceOf(CreatePushSubscriptions::class, $last);
        $this->assertSame(11, $last->version());
        $this->assertSame(TableRegistry::PUSH_SUBSCRIPTIONS, CreatePushSubscriptions::TABLE);
        $this->assertSame(
            'InnoDB',
            $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $wpdb->prefix . CreatePushSubscriptions::TABLE
            ))
        );
    }

    public function test_an_endpoint_has_one_row(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . CreatePushSubscriptions::TABLE;
        $row = [
            '_id' => str_repeat('a', 24),
            'profile_id' => str_repeat('b', 24),
            'subscription_id' => 'abc',
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/x',
            'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/x'),
            'p256dh' => 'key',
            'auth' => 'secret',
            'created_at' => '2026-12-10 10:00:00.000',
            'updated_at' => '2026-12-10 10:00:00.000',
        ];
        $this->assertSame(1, $wpdb->insert($table, $row));

        $suppress = $wpdb->suppress_errors(true);
        try {
            $again = $wpdb->insert($table, ['_id' => str_repeat('c', 24), 'profile_id' => str_repeat('d', 24)] + $row);
        } finally {
            $wpdb->suppress_errors($suppress);
        }

        $this->assertFalse($again);
        $this->assertSame('web', $wpdb->get_var($wpdb->prepare('SELECT platform FROM %i', $table)));
    }

    public function test_push_is_off_for_members_without_a_subscription(): void
    {
        global $wpdb;
        $tables = new TableRegistry($wpdb->prefix);
        $profiles = $tables->name(TableRegistry::PROFILES);
        $column = $wpdb->get_row(
            $wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $profiles, 'settings_notifications_push')
        );
        $this->assertSame('0', $column->Default ?? null, 'The column defaults to off.');

        $subscribed = $this->profile('subscribed', 1);
        $unsubscribed = $this->profile('unsubscribed', 1);
        $wpdb->insert($tables->name(TableRegistry::PUSH_SUBSCRIPTIONS), [
            '_id' => str_repeat('e', 24),
            'profile_id' => $subscribed,
            'subscription_id' => 'abc',
            'endpoint' => 'https://push.example.com/1',
            'endpoint_hash' => hash('sha256', 'https://push.example.com/1'),
            'p256dh' => 'key',
            'auth' => 'secret',
            'created_at' => '2026-12-10 10:00:00.000',
            'updated_at' => '2026-12-10 10:00:00.000',
        ]);

        $changes = [];
        $installer = new SchemaInstaller(
            $wpdb,
            $tables,
            static function (array $queries) use (&$changes) {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                $changes = dbDelta($queries);

                return $changes;
            }
        );
        (new CreatePushSubscriptions($installer, $wpdb, $tables))->up();

        $this->assertSame([], $changes, 'Running it again changes nothing.');
        $push = static fn (string $id): string => (string) $wpdb->get_var(
            $wpdb->prepare('SELECT settings_notifications_push FROM %i WHERE _id = %s', $profiles, $id)
        );
        $this->assertSame('1', $push($subscribed));
        $this->assertSame('0', $push($unsubscribed));
    }

    /**
     * Inserts a bare profile; returns its id.
     */
    private function profile(string $name, int $push): string
    {
        global $wpdb;
        $id = substr(hash('sha256', $name), 0, 24);
        $this->assertSame(1, $wpdb->insert($wpdb->prefix . 'quelora_profiles', [
            '_id' => $id,
            'author' => hash('sha256', $name),
            'name' => substr($name, 0, 15),
            'lastActivityDate' => '2026-12-10 10:00:00.000',
            'trust_last_calc' => '2026-12-10 10:00:00.000',
            'lastActivityViewed' => '2026-12-10 10:00:00.000',
            'created_at' => '2026-12-10 10:00:00.000',
            'updated_at' => '2026-12-10 10:00:00.000',
            'settings_notifications_push' => $push,
        ]));

        return $id;
    }
}
