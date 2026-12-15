<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Repository\RateEventRepository;
use Quelora\Comments\Infrastructure\Database\Schema\CreateRateEvents;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\RateLimit\RateWindow;
use WP_UnitTestCase;

/**
 * Migration 8 (decision D88): the rate events table is the eighth migration, installed with the others (SchemaTest
 * compares it with the current schema), running it again changes nothing, and each site of a network gets a table
 * of its own.
 */
final class CreateRateEventsTest extends WP_UnitTestCase
{
    public function test_the_table_is_migration_8(): void
    {
        global $wpdb;
        $migration = Migrations::all($wpdb)[7];

        $this->assertInstanceOf(CreateRateEvents::class, $migration);
        $this->assertSame(8, $migration->version());
        $this->assertSame(TableRegistry::RATE_EVENTS, CreateRateEvents::TABLE);
        $this->assertContains($wpdb->prefix . 'quelora_rate_events', (new TableRegistry($wpdb->prefix))->all());
    }

    public function test_the_migration_created_the_table_on_this_site(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'quelora_rate_events';

        $this->assertSame(
            'InnoDB',
            $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $table
            ))
        );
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

        (new CreateRateEvents($installer))->up();

        $this->assertSame([], $changes);
    }

    public function test_on_multisite_each_site_gets_a_table_of_its_own(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Multisite only: composer test:integration:multisite.');
        }
        global $wpdb;
        $mainTables = new TableRegistry($wpdb->prefix);
        $site = self::factory()->blog->create();
        $window = new RateWindow(str_repeat('a', 64), 1796428800);

        switch_to_blog($site);
        try {
            $tables = new TableRegistry($wpdb->prefix);
            $this->assertNotSame(
                $mainTables->name(TableRegistry::RATE_EVENTS),
                $tables->name(TableRegistry::RATE_EVENTS)
            );
            (new CreateRateEvents(new SchemaInstaller($wpdb, $tables)))->up();
            $events = new RateEventRepository($wpdb, $tables);
            $events->add([$window]);
            $events->add([$window]);

            $this->assertSame([2], $events->counts([$window]));
        } finally {
            restore_current_blog();
        }
        $main = new RateEventRepository($wpdb, $mainTables);
        $this->assertSame([0], $main->counts([$window]), 'The table of the main site is untouched.');
    }
}
