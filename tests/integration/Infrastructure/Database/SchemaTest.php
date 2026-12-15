<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database;

use Quelora\Comments\Infrastructure\Database\Schema\SchemaInstaller;
use Quelora\Comments\Infrastructure\Database\Schema\CurrentSchema;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_UnitTestCase;

/**
 * Checks the installed tables against the current schema (CurrentSchema: the version 1 tables with the columns later
 * migrations add): columns (type, nullability, default, character set), indexes and engine. The plugin's migrations
 * install real tables on plugins_loaded, before the test framework starts turning CREATE TABLE into temporary tables.
 */
final class SchemaTest extends WP_UnitTestCase
{
    public function test_every_table_is_installed(): void
    {
        global $wpdb;
        $registry = new TableRegistry($wpdb->prefix);

        foreach ($registry->all() as $table) {
            $engine = $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                    $table
                )
            );
            $this->assertSame('InnoDB', $engine, "{$table} exists and uses InnoDB");
        }
        $this->assertSame(TableRegistry::baseNames(), array_keys(CurrentSchema::statements()));
    }

    public function test_installing_again_changes_nothing(): void
    {
        global $wpdb;
        $installer = new SchemaInstaller($wpdb, new TableRegistry($wpdb->prefix));

        $this->assertSame([], $installer->install(CurrentSchema::statements()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statements(): iterable
    {
        foreach (CurrentSchema::statements() as $base => $statement) {
            yield $base => [$base, $statement];
        }
    }

    /**
     * @dataProvider statements
     */
    public function test_columns_match_the_statement(string $base, string $statement): void
    {
        global $wpdb;
        $table = (new TableRegistry($wpdb->prefix))->name($base);
        $expected = self::expectedColumns($statement);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME
                FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
                ORDER BY ORDINAL_POSITION',
                $table
            ),
            ARRAY_A
        );
        $actual = [];
        foreach ($rows as $row) {
            $actual[$row['COLUMN_NAME']] = [
                'type' => self::normalizeType((string) $row['COLUMN_TYPE']),
                'null' => 'YES' === $row['IS_NULLABLE'],
                'default' => self::normalizeDefault($row['COLUMN_DEFAULT']),
                'charset' => $row['CHARACTER_SET_NAME'],
                'collation' => $row['COLLATION_NAME'],
            ];
        }

        $this->assertSame(array_keys($expected), array_keys($actual), "{$base}: column names and order");
        foreach ($expected as $column => $spec) {
            $found = $actual[$column];
            $this->assertSame($spec['type'], $found['type'], "{$base}.{$column}: type");
            $this->assertSame($spec['null'], $found['null'], "{$base}.{$column}: nullability");
            $this->assertSame($spec['default'], $found['default'], "{$base}.{$column}: default");
            if (null !== $spec['charset']) {
                $this->assertSame($spec['charset'], $found['charset'], "{$base}.{$column}: character set");
                $this->assertSame($spec['collation'], $found['collation'], "{$base}.{$column}: collation");
            } elseif (null !== $found['charset']) {
                $this->assertSame($wpdb->charset, $found['charset'], "{$base}.{$column}: site character set");
            }
        }
    }

    /**
     * @dataProvider statements
     */
    public function test_indexes_match_the_statement(string $base, string $statement): void
    {
        global $wpdb;
        $table = (new TableRegistry($wpdb->prefix))->name($base);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, INDEX_TYPE
                FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s
                ORDER BY INDEX_NAME, SEQ_IN_INDEX',
                $table
            ),
            ARRAY_A
        );
        $actual = [];
        foreach ($rows as $row) {
            $name = (string) $row['INDEX_NAME'];
            $kind = '0' === (string) $row['NON_UNIQUE'] ? 'unique' : 'key';
            if ('FULLTEXT' === $row['INDEX_TYPE']) {
                $kind = 'fulltext';
            } elseif ('PRIMARY' === $name) {
                $kind = 'primary';
            }
            $prefix = null === $row['SUB_PART'] ? '' : "({$row['SUB_PART']})";
            $actual[$name]['kind'] = $kind;
            $actual[$name]['columns'][] = $row['COLUMN_NAME'] . $prefix;
        }
        ksort($actual);

        $this->assertSame(self::expectedIndexes($statement), $actual, "{$base}: indexes");
    }

    /**
     * Column definitions of a statement.
     *
     * @return array<string, array{type: string, null: bool, default: ?string, charset: ?string, collation: ?string}>
     */
    private static function expectedColumns(string $statement): array
    {
        $columns = [];
        foreach (explode("\n", $statement) as $line) {
            $pattern = '/^\s*(\w+) ([a-z]+(?:\(\d+(?:,\d+)?\))?(?: unsigned)?)'
                . '(?: CHARACTER SET (\w+) COLLATE (\w+))? (NOT NULL|NULL)(?: DEFAULT (.+?))?,?$/';
            if (1 !== preg_match($pattern, $line, $m)) {
                continue;
            }
            $default = $m[6] ?? '';
            $columns[$m[1]] = [
                'type' => self::normalizeType($m[2]),
                'null' => 'NULL' === $m[5],
                'default' => '' === $default ? null : self::normalizeDefault($default),
                'charset' => '' === $m[3] ? null : $m[3],
                'collation' => '' === $m[4] ? null : $m[4],
            ];
        }

        return $columns;
    }

    /**
     * Index definitions of a statement, sorted by name.
     *
     * @return array<string, array{kind: string, columns: list<string>}>
     */
    private static function expectedIndexes(string $statement): array
    {
        $indexes = [];
        foreach (explode("\n", $statement) as $line) {
            if (1 === preg_match('/^\s*PRIMARY KEY  \(([^)]+)\)/', $line, $m)) {
                $indexes['PRIMARY'] = ['kind' => 'primary', 'columns' => explode(',', $m[1])];
            } elseif (1 === preg_match('/^\s*(UNIQUE KEY|FULLTEXT KEY|KEY) (\w+) \((.+)\),?$/', $line, $m)) {
                $kind = ['UNIQUE KEY' => 'unique', 'FULLTEXT KEY' => 'fulltext', 'KEY' => 'key'][$m[1]];
                $indexes[$m[2]] = ['kind' => $kind, 'columns' => explode(',', $m[3])];
            }
        }
        ksort($indexes);

        return $indexes;
    }

    /**
     * Integer display widths are dropped: MySQL 8 no longer reports them, MariaDB and MySQL 5.7 do.
     */
    private static function normalizeType(string $type): string
    {
        return (string) preg_replace('/^((?:tiny|small|medium|big)?int)\(\d+\)/', '$1', strtolower($type));
    }

    /**
     * MariaDB reports string defaults quoted and a missing default as the string NULL; MySQL reports neither.
     */
    private static function normalizeDefault(?string $default): ?string
    {
        if (null === $default || 'NULL' === $default) {
            return null;
        }

        return trim($default, "'");
    }
}
