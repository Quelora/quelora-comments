<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Schema\AddJobStartedAt;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\Schema\TablesV1;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Migration 4 on the jobs table as sites had it before: it gets `started_at` and its index, keeps its rows, then
 * equals the current schema, and running it again changes nothing.
 *
 * The table is a real one under its own prefix, dropped afterwards. Creating and altering it commits the test's
 * transaction, so the test writes nothing else.
 */
final class AddJobStartedAtTest extends WP_UnitTestCase
{
    /** Prefix of the scratch table, after the site's. */
    private const PREFIX = 'qlcjobstart_';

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
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $this->scratch->name(TableRegistry::JOBS)));
        add_filter('query', [$this, '_drop_temporary_tables']);
        add_filter('query', [$this, '_create_temporary_tables']);
        parent::tear_down();
    }

    public function test_the_jobs_table_gets_its_start_column_and_index_once(): void
    {
        global $wpdb;
        $table = $this->scratch->name(TableRegistry::JOBS);
        $wpdb->insert($table, [
            '_id' => str_repeat('a', 24),
            'type' => 'activity-purge',
            'payload' => '{}',
            'status' => 'success',
            'attempts' => 1,
            'run_after' => '2026-12-01 00:00:00.000',
            'created_at' => '2026-12-01 00:00:00.000',
            'updated_at' => '2026-12-01 00:00:01.000',
        ]);
        $migration = new AddJobStartedAt($wpdb, $this->scratch);

        $this->assertSame(4, $migration->version());
        $migration->up();

        $this->assertSame([1, 1], $this->counts());
        $this->assertNull(
            $wpdb->get_var($wpdb->prepare('SELECT started_at FROM %i', $table)),
            'A job that ran before keeps an unknown start.'
        );
        $this->assertSame(
            [],
            (new SchemaInstaller($wpdb, $this->scratch))->install($this->statements(CurrentSchema::statements())),
            'The column and the index are the ones the current schema declares.'
        );

        $migration->up();

        $this->assertSame([1, 1], $this->counts(), 'Running it again adds nothing.');
    }

    /**
     * The jobs table's statement, for the scratch prefix.
     *
     * @param array<string, string> $statements
     * @return array<string, string>
     */
    private function statements(array $statements): array
    {
        global $wpdb;

        return [
            TableRegistry::JOBS => str_replace(
                '{prefix}',
                $wpdb->prefix . self::PREFIX,
                $statements[TableRegistry::JOBS]
            ),
        ];
    }

    /**
     * Number of `started_at` columns and index entries.
     *
     * @return list<int>
     */
    private function counts(): array
    {
        global $wpdb;
        $table = $this->scratch->name(TableRegistry::JOBS);

        return [
            count($wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, 'started\_at'))),
            count($wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'started_at'))),
        ];
    }
}
