<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\QueryError;
use wpdb;

/**
 * Shared plumbing of the extension's repositories: table names and error checks. Every query is written in the
 * subclass, inline in `$wpdb->prepare()`, so the WordPress.DB sniffs check each one; wpdb reports failures only
 * through return values and `last_error`, which become exceptions here, so a failed write inside a transaction rolls
 * it back instead of passing for "no row".
 */
abstract class TableAccess
{
    /**
     * @param wpdb               $db     WordPress database access.
     * @param GamificationTables $tables The extension's table names on this site.
     */
    public function __construct(protected wpdb $db, protected GamificationTables $tables)
    {
    }

    /**
     * Full name of one of the extension's tables.
     */
    protected function table(string $base): string
    {
        return $this->tables->name($base);
    }

    /**
     * Throws when the last statement failed.
     *
     * @param int|bool|null $result Return value of the wpdb call.
     * @throws DatabaseError
     */
    protected function failOn(int|bool|null $result, string $table, string $action): void
    {
        if (false !== $result && '' === $this->db->last_error) {
            return;
        }
        $error = QueryError::from($table, $action, $this->db->last_error);
        throw $error;
    }

    /**
     * Runs a write and returns the affected rows, with wpdb's own error output off.
     *
     * @throws DatabaseError
     */
    protected function write(string $query, string $table, string $action): int
    {
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared by callers.
        $result = $wpdb->query($query);
        $wpdb->suppress_errors($suppressed);
        $this->failOn($result, $table, $action);

        return (int) $result;
    }

    /**
     * Inserts a row of one of the extension's tables; null writes NULL, a bool 0 or 1.
     *
     * @param array<string, string|int|float|bool|null> $values Column => value.
     * @throws DatabaseError A DuplicateRow when a unique key refuses it.
     */
    protected function insertRow(string $base, array $values): void
    {
        $table = $this->table($base);
        [$data, $formats] = self::typed($values);
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the extension's own table.
        $result = $wpdb->insert($table, $data, $formats);
        $wpdb->suppress_errors($suppressed);
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * Sets columns of the row with this `_id`; the others keep their values.
     *
     * @param array<string, string|int|float|bool|null> $values Column => value; at least one.
     * @throws DatabaseError A DuplicateRow when a unique key refuses the new values.
     */
    protected function updateRow(string $base, string $id, array $values): void
    {
        $table = $this->table($base);
        [$data, $formats] = self::typed($values);
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the extension's own table.
        $result = $wpdb->update($table, $data, ['_id' => $id], $formats, ['%s']);
        $wpdb->suppress_errors($suppressed);
        $this->failOn($result, $table, 'update');
    }

    /**
     * Rows from get_results(ARRAY_A), checked for errors.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    protected function rows(string $query, string $table): array
    {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared by callers.
        $rows = $wpdb->get_results($query, ARRAY_A);
        $this->failOn(true, $table, 'read from');

        return is_array($rows) ? $rows : [];
    }

    /**
     * One row from get_row(ARRAY_A), checked for errors.
     *
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    protected function row(string $query, string $table): ?array
    {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- prepared by callers.
        $row = $wpdb->get_row($query, ARRAY_A);
        $this->failOn(true, $table, 'read from');

        return is_array($row) ? $row : null;
    }

    /**
     * The data and formats wpdb::insert() and wpdb::update() expect: null → NULL, int and bool → integer, float →
     * its shortest exact text, string → string.
     *
     * @param array<string, string|int|float|bool|null> $values
     * @return array{array<string, string|int|null>, list<string>}
     */
    private static function typed(array $values): array
    {
        $data = [];
        $formats = [];
        foreach ($values as $column => $value) {
            if (is_float($value)) {
                $data[$column] = (string) $value;
                $formats[] = '%s';
            } elseif (is_bool($value)) {
                $data[$column] = $value ? 1 : 0;
                $formats[] = '%d';
            } else {
                $data[$column] = $value;
                $formats[] = is_int($value) ? '%d' : '%s';
            }
        }

        return [$data, $formats];
    }
}
