<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentTranslates;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 6 (decision D83): the translations table is the sixth migration, installed with the others (SchemaTest
 * compares it with the current schema), and running it again on an installed site changes nothing.
 */
final class CreateCommentTranslatesTest extends WP_UnitTestCase
{
    public function test_the_table_is_migration_6(): void
    {
        global $wpdb;
        $migration = Migrations::all($wpdb)[5];

        $this->assertInstanceOf(CreateCommentTranslates::class, $migration);
        $this->assertSame(6, $migration->version());
        $this->assertSame(TableRegistry::COMMENT_TRANSLATES, CreateCommentTranslates::TABLE);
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

        (new CreateCommentTranslates($installer))->up();

        $this->assertSame([], $changes);
    }
}
