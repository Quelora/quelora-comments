<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

/**
 * Creates or updates tables from CREATE TABLE statements through dbDelta().
 *
 * dbDelta() reports problems only through `$wpdb->last_error` and skips what it cannot parse, so every table is
 * checked afterwards: a missing table fails the migration instead of leaving a half-installed schema.
 */
final class SchemaInstaller
{
    /** @var Closure(list<string>): mixed */
    private Closure $dbDelta;

    /**
     * @param wpdb                          $db      Database access (prefix, charset, error reporting).
     * @param TableRegistry                 $tables  Table names of the current site.
     * @param (Closure(list<string>): mixed)|null $dbDelta Test seam; defaults to WordPress's dbDelta().
     */
    public function __construct(private wpdb $db, private TableRegistry $tables, ?Closure $dbDelta = null)
    {
        $this->dbDelta = $dbDelta ?? static function (array $queries) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';

            return dbDelta($queries);
        };
    }

    /**
     * Applies the statements, keyed by base table name.
     *
     * @param array<string, string> $statements CREATE TABLE statements with `{prefix}` and `{charset_collate}`.
     * @return array<array-key, string> What dbDelta() changed (empty when every table already matched).
     * @throws DatabaseError When a statement fails or a table is missing afterwards.
     */
    public function install(array $statements): array
    {
        $queries = [];
        foreach ($statements as $base => $statement) {
            // Resolving through the registry rejects any table the plugin does not own.
            $this->tables->name($base);
            $queries[] = $this->render($statement);
        }

        $this->db->last_error = '';
        $changes = ($this->dbDelta)($queries);
        if ('' !== $this->db->last_error) {
            $message = sprintf('Creating the tables failed: %s', $this->db->last_error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged and shown escaped.
            throw new DatabaseError($message);
        }

        foreach (array_keys($statements) as $base) {
            $name = $this->tables->name($base);
            if (!$this->exists($name)) {
                $message = sprintf('Table %s was not created.', $name);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged and shown escaped.
                throw new DatabaseError($message);
            }
        }

        return is_array($changes) ? array_map('strval', $changes) : [];
    }

    /**
     * Whether a table can be read. Unlike SHOW TABLES, this also sees temporary tables.
     */
    private function exists(string $name): bool
    {
        $suppressed = $this->db->suppress_errors(true);
        $result = $this->db->query($this->db->prepare('SELECT 1 FROM %i LIMIT 0', $name));
        $this->db->suppress_errors($suppressed);
        $this->db->last_error = '';

        return false !== $result;
    }

    /**
     * Replaces the placeholders of a statement for the current site.
     */
    public function render(string $statement): string
    {
        return strtr(
            $statement,
            [
                '{prefix}' => $this->db->prefix,
                '{charset_collate}' => $this->db->get_charset_collate(),
            ]
        );
    }
}
