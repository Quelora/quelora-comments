<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the lock must bypass the object cache (see below).

/**
 * Lock stored as a row of the options table.
 *
 * add_option() is not atomic (it checks, then writes with ON DUPLICATE KEY UPDATE), so two requests could both
 * believe they hold the lock. The row is therefore created with INSERT IGNORE, which succeeds for exactly one
 * process because option_name is unique. The value is `<expiry timestamp>:<random token>`: the expiry lets another
 * process take over a lock left by a crashed request, and the token makes renew() and release() act only on the
 * lock this process holds. Queries bypass the object cache on purpose: the lock must reflect the database.
 */
final class OptionLock implements Lock
{
    /**
     * Value of the row this process created, or null when it does not hold the lock.
     */
    private ?string $held = null;

    /**
     * @param wpdb              $db    WordPress database access.
     * @param string            $name  Option name of the lock row.
     * @param int               $ttl   Seconds after which a held lock is considered abandoned.
     * @param \Closure(): int   $clock Returns the current Unix time.
     */
    public function __construct(
        private wpdb $db,
        private string $name,
        private int $ttl,
        private \Closure $clock
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function acquire(): bool
    {
        if (null !== $this->held) {
            return $this->renew();
        }
        if ($this->insert()) {
            return true;
        }

        // Held by someone else: take it over only if it expired, and only if nobody else did first.
        $wpdb = $this->db;
        $current = $wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->name)
        );
        $this->failOnError('read');
        if (null === $current) {
            // Released between the insert and the read.
            return $this->insert();
        }
        if (self::expiryOf((string) $current) > ($this->clock)()) {
            return false;
        }

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $this->name,
                $current
            )
        );
        $this->failOnError('take over');

        return 1 === $deleted && $this->insert();
    }

    /**
     * {@inheritDoc}
     */
    public function renew(): bool
    {
        if (null === $this->held) {
            return false;
        }

        $wpdb = $this->db;
        $value = $this->newValue();
        $updated = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                $value,
                $this->name,
                $this->held
            )
        );
        $this->failOnError('renew');

        $this->held = 1 === $updated ? $value : null;

        return null !== $this->held;
    }

    /**
     * {@inheritDoc}
     */
    public function release(): void
    {
        if (null === $this->held) {
            return;
        }

        $wpdb = $this->db;
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $this->name,
                $this->held
            )
        );
        $this->held = null;
    }

    /**
     * Creates the lock row; true only for the process whose insert created it.
     */
    private function insert(): bool
    {
        $wpdb = $this->db;
        $value = $this->newValue();
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
                $this->name,
                $value
            )
        );
        $this->failOnError('create');

        if (1 !== $inserted) {
            return false;
        }
        $this->held = $value;

        return true;
    }

    /**
     * A fresh row value: the expiry, then a token no other process can produce.
     */
    private function newValue(): string
    {
        return (($this->clock)() + $this->ttl) . ':' . bin2hex(random_bytes(8));
    }

    /**
     * Expiry timestamp stored in a row value (rows written by older versions hold only the timestamp).
     */
    private static function expiryOf(string $value): int
    {
        return (int) explode(':', $value, 2)[0];
    }

    /**
     * Turns a database error of the last query into an exception, so it is reported instead of read as "held".
     *
     * @throws DatabaseError
     */
    private function failOnError(string $action): void
    {
        if ('' !== $this->db->last_error) {
            $message = sprintf('Could not %1$s the lock %2$s: %3$s', $action, $this->name, $this->db->last_error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output: stored, then escaped by MigrationErrorNotice.
            throw new DatabaseError($message);
        }
    }
}
// phpcs:enable
