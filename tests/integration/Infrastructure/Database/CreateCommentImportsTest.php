<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\CreateCommentImports;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 7 (stage 4.8): the import map of native comments, installed with the others (SchemaTest compares it
 * with the current schema), and running it again on an installed site changes nothing.
 */
final class CreateCommentImportsTest extends WP_UnitTestCase
{
    public function test_the_table_is_migration_7(): void
    {
        global $wpdb;
        $migration = Migrations::all($wpdb)[6];

        $this->assertInstanceOf(CreateCommentImports::class, $migration);
        $this->assertSame(7, $migration->version());
        $this->assertSame(TableRegistry::COMMENT_IMPORTS, CreateCommentImports::TABLE);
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

        (new CreateCommentImports($installer))->up();

        $this->assertSame([], $changes);
    }
}
