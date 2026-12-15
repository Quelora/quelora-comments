<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Migrations;
use Quelora\Comments\Infrastructure\Database\Schema\AddCounterIndexes;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 12 on the posts and profiles tables as sites had them before it (task 11.2, specs/blocks.md §8): each
 * gets the index of its comment counter, the tables then equal the current schema, and running it again changes
 * nothing.
 *
 * The tables are real ones under their own prefix, dropped afterwards (the FULLTEXT indexes cannot live in an InnoDB
 * temporary table). Creating and altering them commits the test's transaction, so the test writes nothing else.
 */
final class AddCounterIndexesTest extends WP_UnitTestCase
{
    /** Prefix of the scratch tables, after the site's. */
    private const PREFIX = 'qlccountidx_';

    private TableRegistry $scratch;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $this->scratch = new TableRegistry($wpdb->prefix . self::PREFIX);
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        (new SchemaInstaller($wpdb, $this->scratch))->install($this->statements(true));
    }

    public function tear_down(): void
    {
        global $wpdb;
        foreach (array_keys(AddCounterIndexes::DEFINITIONS) as $base) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->scratch->name($base)));
        }
        add_filter('query', [$this, '_drop_temporary_tables']);
        add_filter('query', [$this, '_create_temporary_tables']);
        parent::tear_down();
    }

    public function test_it_is_migration_12(): void
    {
        global $wpdb;
        $migration = Migrations::all($wpdb)[11];

        $this->assertInstanceOf(AddCounterIndexes::class, $migration);
        $this->assertSame(12, $migration->version());
    }

    public function test_the_tables_get_their_counter_index_once(): void
    {
        global $wpdb;
        $migration = new AddCounterIndexes($wpdb, $this->scratch);
        $this->assertSame([0, 0], $this->indexCounts());

        $migration->up();

        $this->assertSame([1, 1], $this->indexCounts());
        $this->assertSame(
            [],
            (new SchemaInstaller($wpdb, $this->scratch))->install($this->statements(false)),
            'The indexes are the ones the current schema declares.'
        );

        $migration->up();

        $this->assertSame([1, 1], $this->indexCounts(), 'Running it again adds nothing.');
    }

    /**
     * The current statements of both tables for the scratch prefix, without the migration's indexes when asked.
     *
     * @return array<string, string>
     */
    private function statements(bool $before): array
    {
        global $wpdb;
        $current = CurrentSchema::statements();
        $scratch = [];
        foreach (AddCounterIndexes::DEFINITIONS as $base => $definition) {
            $statement = $before ? str_replace(",\n  " . $definition, '', $current[$base]) : $current[$base];
            $this->assertSame($before, $statement !== $current[$base], 'The current schema lists the index.');
            $scratch[$base] = str_replace('{prefix}', $wpdb->prefix . self::PREFIX, $statement);
        }

        return $scratch;
    }

    /**
     * Number of index entries of each table's counter index.
     *
     * @return list<int>
     */
    private function indexCounts(): array
    {
        global $wpdb;
        $counts = [];
        foreach (['commentCount', 'commentsCount'] as $i => $column) {
            $base = array_keys(AddCounterIndexes::DEFINITIONS)[$i];
            $rows = $wpdb->get_results(
                $wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $this->scratch->name($base), $column)
            );
            $counts[] = count($rows);
        }

        return $counts;
    }
}
