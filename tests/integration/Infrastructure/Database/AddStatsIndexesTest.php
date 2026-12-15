<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Schema\AddCounterIndexes;
use Quelora\Comments\Infrastructure\Database\Schema\AddStatsIndexes;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\Schema\TablesV1;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 3 on the posts, likes and shares tables as sites had them before it: each gets its `created_at` index,
 * the tables then equal the current schema, and running it again changes nothing.
 *
 * The tables are real ones under their own prefix, dropped afterwards (the posts table's FULLTEXT index cannot live
 * in an InnoDB temporary table). Creating and altering them commits the test's transaction, so the test writes
 * nothing else.
 */
final class AddStatsIndexesTest extends WP_UnitTestCase
{
    /** Prefix of the scratch tables, after the site's. */
    private const PREFIX = 'qlcstatsidx_';

    private TableRegistry $scratch;

    public function set_up(): void
    {
        parent::set_up();
        global $wpdb;
        $this->scratch = new TableRegistry($wpdb->prefix . self::PREFIX);
        remove_filter('query', [$this, '_create_temporary_tables']);
        remove_filter('query', [$this, '_drop_temporary_tables']);
        (new SchemaInstaller($wpdb, $this->scratch))->install($this->statements(TablesV1::statements()));
    }

    public function tear_down(): void
    {
        global $wpdb;
        foreach (AddStatsIndexes::TABLES as $base) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->scratch->name($base)));
        }
        add_filter('query', [$this, '_drop_temporary_tables']);
        add_filter('query', [$this, '_create_temporary_tables']);
        parent::tear_down();
    }

    public function test_the_tables_get_their_created_at_index_once(): void
    {
        global $wpdb;
        $migration = new AddStatsIndexes($wpdb, $this->scratch);
        $this->assertSame([0, 0, 0], $this->indexCounts());

        $this->assertSame(3, $migration->version());
        $migration->up();

        $this->assertSame([1, 1, 1], $this->indexCounts());
        $this->assertSame(
            [],
            (new SchemaInstaller($wpdb, $this->scratch))->install($this->statements(CurrentSchema::statements())),
            'The indexes are the ones the current schema declares.'
        );

        $migration->up();

        $this->assertSame([1, 1, 1], $this->indexCounts(), 'Running it again adds nothing.');
    }

    /**
     * The statements of the three tables, for the scratch prefix: SchemaInstaller fills `{prefix}` with the site's.
     *
     * @param array<string, string> $statements
     * @return array<string, string>
     */
    private function statements(array $statements): array
    {
        global $wpdb;
        $scratch = [];
        foreach (AddStatsIndexes::TABLES as $base) {
            // Without the later indexes of migration 12, which this migration does not add.
            $later = AddCounterIndexes::DEFINITIONS[$base] ?? null;
            $statement = null === $later ? $statements[$base] : str_replace(",\n  " . $later, '', $statements[$base]);
            $scratch[$base] = str_replace('{prefix}', $wpdb->prefix . self::PREFIX, $statement);
        }

        return $scratch;
    }

    /**
     * Number of `created_at` index entries of each table.
     *
     * @return list<int>
     */
    private function indexCounts(): array
    {
        global $wpdb;
        $counts = [];
        foreach (AddStatsIndexes::TABLES as $base) {
            $rows = $wpdb->get_results(
                $wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $this->scratch->name($base), 'created_at')
            );
            $counts[] = count($rows);
        }

        return $counts;
    }
}
