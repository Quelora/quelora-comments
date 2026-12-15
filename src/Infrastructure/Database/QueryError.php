<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

/**
 * Turns the error text wpdb reports (`$wpdb->last_error`) into the plugin's exceptions.
 *
 * wpdb exposes no error number, only the server's message, so unique violations (MySQL/MariaDB error 1062) are
 * recognised by their message: `Duplicate entry '<value>' for key '<index>'`. MySQL 8 qualifies the index with the
 * table name (`'wp_quelora_posts.entity'`); MariaDB and MySQL 5.7 do not.
 */
final class QueryError
{
    private const DUPLICATE = "/^Duplicate entry '.*' for key '([^']+)'$/s";

    /**
     * The exception for an error reported while writing to or reading from a table.
     *
     * @param string $table     Full name of the table the statement targeted.
     * @param string $action    What was attempted, for the message (for example `insert into`).
     * @param string $lastError The text of `$wpdb->last_error`; may be empty when wpdb failed before querying.
     */
    public static function from(string $table, string $action, string $lastError): DuplicateRow|DatabaseError
    {
        if (1 === preg_match(self::DUPLICATE, $lastError, $match)) {
            $key = $match[1];
            $dot = strrpos($key, '.');

            return new DuplicateRow($table, false === $dot ? $key : substr($key, $dot + 1));
        }

        $reason = '' === $lastError ? 'wpdb refused the values' : $lastError;

        return new DatabaseError(sprintf('Could not %1$s %2$s: %3$s', $action, $table, $reason));
    }
}
