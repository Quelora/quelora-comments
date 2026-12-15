<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the import writes the plugin's own tables, in batches, uncached.

/**
 * The import's writes (specs/migration-format.md "Import", step 3): multi-row statements keyed by `_id`, so a batch
 * run twice leaves the same rows. A batch is cut into statements of at most 200 rows and about 1 MB of values, below
 * every MySQL server's packet limit.
 *
 * - upsert(): `INSERT … ON DUPLICATE KEY UPDATE` of the package's columns; the columns it does not list (local-only:
 *   `wp_post_id`, `wp_user_id`, `toxicity_score`, …) keep their stored values.
 * - replace(): `REPLACE`, for the tables nothing local hangs from (relations, activities, child rows): a row that holds
 *   the same unique values under another `_id` gives way to the package's.
 *
 * @phpstan-import-type Row from DocumentRows
 */
final class TableWriter
{
    private const ROWS_PER_STATEMENT = 200;

    private const BYTES_PER_STATEMENT = 1_000_000;

    /** @var (Closure(string): string)|null */
    private ?Closure $names;

    /**
     * @param wpdb                          $db     Database access.
     * @param TableRegistry                 $tables The plugin's table names.
     * @param (Closure(string): string)|null $names A table's full name from its base name, for the tables of an
     *                                              extension (PackageImporter); null for the plugin's.
     */
    public function __construct(private wpdb $db, private TableRegistry $tables, ?Closure $names = null)
    {
        $this->names = $names;
    }

    /**
     * Inserts the rows or updates those whose `_id` (or another unique key) exists.
     *
     * @param string               $base        The table's base name (TableRegistry).
     * @param list<Row>            $rows        Rows with the same columns, in the same order.
     * @param list<string>         $notUpdated  Columns written on insert only.
     * @param array<string, string> $expressions Extra `column = expression` assignments of the update (trusted SQL).
     * @throws DatabaseError
     */
    public function upsert(string $base, array $rows, array $notUpdated = [], array $expressions = []): void
    {
        if ([] === $rows) {
            return;
        }
        $columns = array_keys($rows[0]);
        $update = [];
        $names = [];
        foreach ($columns as $column) {
            if ('_id' !== $column && !in_array($column, $notUpdated, true) && !isset($expressions[$column])) {
                $update[] = '%i = VALUES(%i)';
                $names[] = $column;
                $names[] = $column;
            }
        }
        foreach ($expressions as $column => $expression) {
            $update[] = '%i = ' . $expression;
            $names[] = $column;
        }
        $suffix = ' ON DUPLICATE KEY UPDATE ' . ([] === $update ? '%i = %i' : implode(', ', $update));
        if ([] === $update) {
            $names = ['_id', '_id'];
        }
        $this->write('INSERT INTO', $base, $rows, $suffix, $names);
    }

    /**
     * Replaces the rows (`REPLACE`).
     *
     * @param string    $base The table's base name.
     * @param list<Row> $rows Rows with the same columns, in the same order.
     * @throws DatabaseError
     */
    public function replace(string $base, array $rows): void
    {
        if ([] !== $rows) {
            $this->write('REPLACE INTO', $base, $rows, '', []);
        }
    }

    /**
     * Deletes the rows whose column holds one of the values.
     *
     * @param list<string> $values
     * @throws DatabaseError
     */
    public function deleteWhereIn(string $base, string $column, array $values): void
    {
        foreach (array_chunk($values, 500) as $part) {
            $wpdb = $this->db;
            $table = $this->name($base);
            $wpdb->query(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per value.
                $wpdb->prepare(
                    'DELETE FROM %i WHERE %i IN (' . implode(', ', array_fill(0, count($part), '%s')) . ')',
                    array_merge([$table, $column], $part)
                )
            );
            $this->failOnError($table);
        }
    }

    /**
     * Deletes up to `$limit` rows created at or before the time whose scope columns hold one of the profiles (the
     * relations of the package's profiles, which the package replaces); returns how many.
     *
     * @param list<string> $columns  The columns that name the relation's profile (`profile_id`, `blocker_id`, …): a
     *                               row goes when any of them holds one of the profiles.
     * @param list<string> $profiles Profile `_id`s, at most a few hundred.
     * @throws DatabaseError
     */
    public function deleteCreatedUpTo(string $base, string $time, array $columns, array $profiles, int $limit): int
    {
        if ([] === $columns || [] === $profiles) {
            return 0;
        }
        $wpdb = $this->db;
        $table = $this->name($base);
        $list = implode(', ', array_fill(0, count($profiles), '%s'));
        $scope = [];
        $args = [$table, $time];
        foreach ($columns as $column) {
            $scope[] = '%i IN (' . $list . ')';
            $args = array_merge($args, [$column], $profiles);
        }
        $args[] = $limit;
        $sql = 'DELETE FROM %i WHERE created_at <= %s AND (' . implode(' OR ', $scope) . ') LIMIT %d';
        $deleted = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- placeholders only.
            $wpdb->prepare($sql, $args)
        );
        $this->failOnError($table);

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * Values of `$select` of the rows whose `$column` holds one of the values, by `$column`.
     *
     * @param list<string> $values
     * @param list<string> $select
     * @return list<array<string, string|null>>
     * @throws DatabaseError
     */
    public function rowsWhereIn(string $base, string $column, array $values, array $select): array
    {
        $found = [];
        foreach (array_chunk($values, 500) as $part) {
            $wpdb = $this->db;
            $table = $this->name($base);
            $rows = $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per name, value.
                $wpdb->prepare(
                    'SELECT ' . implode(', ', array_fill(0, count($select), '%i')) . ' FROM %i WHERE %i IN ('
                    . implode(', ', array_fill(0, count($part), '%s')) . ')',
                    array_merge($select, [$table, $column], $part)
                ),
                ARRAY_A
            );
            $this->failOnError($table);
            foreach (is_array($rows) ? $rows : [] as $row) {
                /** @var array<string, string|null> $row */
                $found[] = $row;
            }
        }

        return $found;
    }

    /**
     * Moves a row to another `_id`, and every reference to it (`column` of `table`, optionally only where another
     * column holds a value, such as `fk_type = 'post'`) with it.
     *
     * @param list<array{0: string, 1: string, 2?: array{0: string, 1: string}}> $references
     * @throws DatabaseError
     */
    public function rekey(string $base, string $from, string $to, array $references): void
    {
        $wpdb = $this->db;
        $table = $this->name($base);
        $wpdb->query($wpdb->prepare('UPDATE %i SET _id = %s WHERE _id = %s', $table, $to, $from));
        $this->failOnError($table);
        foreach ($references as $reference) {
            $other = $this->name($reference[0]);
            $sql = 'UPDATE %i SET %i = %s WHERE %i = %s';
            $args = [$other, $reference[1], $to, $reference[1], $from];
            if (isset($reference[2])) {
                $sql .= ' AND %i = %s';
                $args[] = $reference[2][0];
                $args[] = $reference[2][1];
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql holds placeholders only, prepared here.
            $wpdb->query($wpdb->prepare($sql, $args));
            $this->failOnError($other);
        }
    }

    /**
     * Deletes the child rows whose parent (`$column` → `_id` of `$parent`) is gone.
     *
     * @throws DatabaseError
     */
    public function deleteOrphans(string $base, string $column, string $parent): void
    {
        $wpdb = $this->db;
        $table = $this->name($base);
        $wpdb->query($wpdb->prepare(
            'DELETE child FROM %i AS child LEFT JOIN %i AS parent ON parent._id = child.%i WHERE parent._id IS NULL',
            $table,
            $this->name($parent),
            $column
        ));
        $this->failOnError($table);
    }

    /**
     * Writes the rows in statements of bounded size.
     *
     * @param list<Row>    $rows
     * @param list<string> $suffixNames The identifiers of the suffix's placeholders.
     * @throws DatabaseError
     */
    private function write(string $verb, string $base, array $rows, string $suffix, array $suffixNames): void
    {
        $columns = array_keys($rows[0]);
        $statement = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $statement[] = $row;
            foreach ($row as $value) {
                $bytes += is_string($value) ? strlen($value) : 8;
            }
            if (count($statement) >= self::ROWS_PER_STATEMENT || $bytes >= self::BYTES_PER_STATEMENT) {
                $this->statement($verb, $base, $columns, $statement, $suffix, $suffixNames);
                $statement = [];
                $bytes = 0;
            }
        }
        if ([] !== $statement) {
            $this->statement($verb, $base, $columns, $statement, $suffix, $suffixNames);
        }
    }

    /**
     * One multi-row statement. NULL is written as the keyword; every other value through a placeholder, non-ASCII
     * text hex-encoded.
     *
     * @param list<string> $columns
     * @param list<Row>    $rows
     * @param list<string> $suffixNames
     * @throws DatabaseError
     */
    private function statement(
        string $verb,
        string $base,
        array $columns,
        array $rows,
        string $suffix,
        array $suffixNames
    ): void {
        $wpdb = $this->db;
        $table = $this->name($base);
        $values = [];
        $tuples = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                if (null === $value) {
                    $cells[] = 'NULL';
                } elseif (is_int($value)) {
                    $cells[] = '%d';
                    $values[] = $value;
                } elseif (is_float($value)) {
                    $cells[] = '%s';
                    $values[] = self::double($value);
                } elseif (1 === preg_match('/[^\x00-\x7F]/', (string) $value)) {
                    // wpdb sees a table that mixes ascii and utf8mb4 columns as ascii and refuses a plain query
                    // with non-ASCII text ("invalid data"): such text travels hex-encoded (SearchText).
                    $cells[] = 'CONVERT(UNHEX(%s) USING utf8mb4)';
                    $values[] = SearchText::hex((string) $value);
                } else {
                    $cells[] = '%s';
                    $values[] = $value;
                }
            }
            $tuples[] = '(' . implode(', ', $cells) . ')';
        }
        $sql = $verb . ' %i (' . implode(', ', array_fill(0, count($columns), '%i')) . ') VALUES '
            . implode(', ', $tuples) . $suffix;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders and the NULL keyword only, prepared here.
        $wpdb->query($wpdb->prepare($sql, array_merge([$table], $columns, $values, $suffixNames)));
        $this->failOnError($table);
    }

    /**
     * A double as the shortest text that reads back as the same value.
     */
    private static function double(float $value): string
    {
        if (!is_finite($value)) {
            return '0';
        }
        $text = wp_json_encode($value);

        return is_string($text) ? $text : (string) $value;
    }



    /**
     * @throws DatabaseError When the last statement failed.
     */
    private function failOnError(string $table): void
    {
        $wpdb = $this->db;
        if ('' !== $wpdb->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError(sprintf('Could not write %1$s: %2$s', $table, $wpdb->last_error));
        }
    }

    /**
     * A table's full name.
     */
    private function name(string $base): string
    {
        return null === $this->names ? $this->tables->name($base) : ($this->names)($base);
    }
}
