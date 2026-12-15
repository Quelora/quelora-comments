<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

use Closure;
use Throwable;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- transaction control statements have nothing to cache.

/**
 * Runs a unit of work in one InnoDB transaction (specs/data-model.md §1.5: a counter changes in the same transaction
 * as the row write that causes it).
 *
 * Nesting. MySQL has no nested transactions: a START TRANSACTION while one is open silently commits it. So only the
 * outermost run() starts and commits a transaction; an inner run() takes a SAVEPOINT and, on failure, rolls back to
 * it, which lets a repository method be transactional on its own and still compose into a caller's larger unit of
 * work (create a comment and its activity row together).
 *
 * Enclosing transactions this class did not open. The WordPress test suite wraps every test in a transaction that it
 * rolls back afterwards; a START TRANSACTION here would commit it and leak rows into later tests. Rather than probing
 * the connection on every call (MySQL 5.7 has no portable "in transaction" flag, and the probe would cost a query on
 * every write in production), the owner of the connection says so when it builds this object: pass
 * `$insideOuterTransaction = true` and every level, the outermost included, uses savepoints. Production code builds
 * it with the default, because WordPress runs in autocommit mode and opens no transaction of its own.
 *
 * Work after the commit. afterCommit() holds a callback until the outermost run() has committed (in savepoint mode,
 * released its savepoint), and drops it when the run() it was registered in, or one around it, rolls back: what the
 * callback reacts to (a domain event for the plugin's extensions) then never happened. Outside a run() it runs at
 * once, the write it follows being already committed in autocommit mode.
 */
final class Transaction
{
    /**
     * Number of run() calls currently executing.
     */
    private int $depth = 0;

    /**
     * Callbacks waiting for the outermost commit, each with the depth of the run() that holds it.
     *
     * @var list<array{int, Closure(): void}>
     */
    private array $afterCommit = [];

    /**
     * @param wpdb $db                     WordPress database access.
     * @param bool $insideOuterTransaction True when the connection is already inside a transaction this object must
     *                                     never commit (tests).
     */
    public function __construct(private wpdb $db, private bool $insideOuterTransaction = false)
    {
    }

    /**
     * Runs the work and commits it, or rolls everything it wrote back and rethrows when it throws.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     * @throws Throwable Whatever the work throws, rethrown after the rollback; DatabaseError when the transaction
     *                   itself cannot be started or committed.
     */
    public function run(Closure $work): mixed
    {
        $level = $this->depth;
        $savepoint = $level > 0 || $this->insideOuterTransaction;
        $name = 'quelora_' . $level;

        $this->begin($savepoint, $name);
        $this->depth++;
        try {
            $result = $work();
        } catch (Throwable $failure) {
            $this->depth--;
            $this->dropAfter($level);
            $this->rollBack($savepoint, $name);
            throw $failure;
        }
        $this->depth--;
        try {
            $this->commit($savepoint, $name);
        } catch (DatabaseError $failure) {
            $this->dropAfter($level);
            throw $failure;
        }
        $this->settle($level);

        return $result;
    }

    /**
     * Runs the callback once the work around it is committed: at once outside a run(), after the outermost run()
     * commits inside one, never when that work rolls back. The callback must not throw (it runs after the commit,
     * where the caller can no longer undo anything).
     *
     * @param Closure(): void $callback
     */
    public function afterCommit(Closure $callback): void
    {
        if (0 === $this->depth) {
            $callback();
            return;
        }
        $this->afterCommit[] = [$this->depth, $callback];
    }

    /**
     * Whether a run() is executing, so code that must not be called outside a transaction can check.
     */
    public function active(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Forgets the callbacks of the run() at `$level` that failed and of every run() it held.
     */
    private function dropAfter(int $level): void
    {
        $this->afterCommit = array_values(array_filter(
            $this->afterCommit,
            static fn (array $waiting): bool => $waiting[0] <= $level
        ));
    }

    /**
     * After the run() at `$level` committed: an inner one hands its callbacks to the run() around it, so a later
     * failure of a sibling does not drop them; the outermost one runs them, in the order they came.
     */
    private function settle(int $level): void
    {
        if ([] === $this->afterCommit) {
            return;
        }
        if ($level > 0) {
            foreach ($this->afterCommit as $index => $waiting) {
                if ($waiting[0] > $level) {
                    $this->afterCommit[$index][0] = $level;
                }
            }
            return;
        }
        $ready = $this->afterCommit;
        $this->afterCommit = [];
        foreach ($ready as $waiting) {
            ($waiting[1])();
        }
    }

    private function begin(bool $savepoint, string $name): void
    {
        $wpdb = $this->db;
        $result = $savepoint
            ? $wpdb->query($wpdb->prepare('SAVEPOINT %i', $name))
            : $wpdb->query('START TRANSACTION');
        $this->failOn($result, 'start');
    }

    private function commit(bool $savepoint, string $name): void
    {
        $wpdb = $this->db;
        $result = $savepoint
            ? $wpdb->query($wpdb->prepare('RELEASE SAVEPOINT %i', $name))
            : $wpdb->query('COMMIT');
        $this->failOn($result, 'commit');
    }

    /**
     * Rolls back after a failure. Errors here are swallowed on purpose: the original exception is the one worth
     * reporting, and a deadlock has already rolled the whole transaction back, so the savepoint may be gone.
     */
    private function rollBack(bool $savepoint, string $name): void
    {
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        if ($savepoint) {
            $wpdb->query($wpdb->prepare('ROLLBACK TO SAVEPOINT %i', $name));
        } else {
            $wpdb->query('ROLLBACK');
        }
        $wpdb->suppress_errors($suppressed);
    }

    /**
     * @param int|bool $result Return value of wpdb::query().
     * @throws DatabaseError
     */
    private function failOn(int|bool $result, string $action): void
    {
        if (false !== $result && '' === $this->db->last_error) {
            return;
        }
        $message = sprintf('Could not %1$s a transaction: %2$s', $action, $this->db->last_error);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers log it.
        throw new DatabaseError($message);
    }
}
// phpcs:enable
