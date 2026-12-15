<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreateFollowerTables;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 9 (decision D89): the followers and follow requests tables, installed with the others (SchemaTest
 * compares them with the current schema), running it again changes nothing, and each site of a network gets tables
 * of its own.
 */
final class CreateFollowerTablesTest extends WP_UnitTestCase
{
    public function test_the_tables_are_migration_9(): void
    {
        global $wpdb;
        $migrations = Migrations::all($wpdb);
        $migration = $migrations[8] ?? null;

        $this->assertInstanceOf(CreateFollowerTables::class, $migration);
        $this->assertSame(9, $migration->version());
        $this->assertSame(TableRegistry::PROFILE_FOLLOWERS, CreateFollowerTables::FOLLOWERS);
        $this->assertSame(TableRegistry::PROFILE_FOLLOW_REQUESTS, CreateFollowerTables::REQUESTS);
    }

    public function test_the_migration_created_both_tables_on_this_site(): void
    {
        global $wpdb;
        foreach (['quelora_profile_followers', 'quelora_profile_follow_requests'] as $base) {
            $this->assertSame(
                'InnoDB',
                $wpdb->get_var($wpdb->prepare(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                    $wpdb->prefix . $base
                )),
                $base
            );
        }
    }

    public function test_a_pair_has_one_follower_row(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'quelora_profile_followers';
        $row = [
            '_id' => str_repeat('a', 24),
            'profile_id' => str_repeat('b', 24),
            'follower_id' => str_repeat('c', 24),
            'created_at' => '2026-12-08 10:00:00.000',
        ];
        $this->assertSame(1, $wpdb->insert($table, $row));

        $suppress = $wpdb->suppress_errors(true);
        try {
            $again = $wpdb->insert($table, ['_id' => str_repeat('d', 24)] + $row);
        } finally {
            $wpdb->suppress_errors($suppress);
        }

        $this->assertFalse($again);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        global $wpdb;
        $changes = [];
        $installer = new SchemaInstaller(
            $wpdb,
            new TableRegistry($wpdb->prefix),
            static function (array $queries) use (&$changes) {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                $changes = dbDelta($queries);

                return $changes;
            }
        );

        (new CreateFollowerTables($installer))->up();

        $this->assertSame([], $changes);
    }

    public function test_on_multisite_each_site_gets_tables_of_its_own(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        global $wpdb;
        $mainTables = new TableRegistry($wpdb->prefix);
        $site = self::factory()->blog->create();
        $row = [
            '_id' => str_repeat('e', 24),
            'profile_id' => str_repeat('f', 24),
            'follower_id' => str_repeat('0', 24),
            'created_at' => '2026-12-08 10:00:00.000',
        ];

        switch_to_blog($site);
        try {
            $tables = new TableRegistry($wpdb->prefix);
            $this->assertNotSame(
                $mainTables->name(TableRegistry::PROFILE_FOLLOWERS),
                $tables->name(TableRegistry::PROFILE_FOLLOWERS)
            );
            (new CreateFollowerTables(new SchemaInstaller($wpdb, $tables)))->up();
            $this->assertSame(1, $wpdb->insert($tables->name(TableRegistry::PROFILE_FOLLOWERS), $row));
            $this->assertSame(
                '0',
                $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM %i',
                    $tables->name(TableRegistry::PROFILE_FOLLOW_REQUESTS)
                ))
            );
        } finally {
            restore_current_blog();
        }
        $this->assertSame(
            '0',
            $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE _id = %s',
                $mainTables->name(TableRegistry::PROFILE_FOLLOWERS),
                $row['_id']
            )),
            'The table of the main site is untouched.'
        );
    }
}
