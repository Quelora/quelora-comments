<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- counters must be read from the database, never from a cache.

/**
 * The denormalized counters (specs/data-model.md §12) and the only code that changes them.
 *
 * A counter changes with `SET c = c + n`, never read-modify-write (§1.5), so concurrent requests cannot lose an
 * update. Callers run the change inside the transaction of the row write that causes it. Counters are signed: the
 * original's `$inc: -1` can go below zero and imported values must survive, so nothing clamps at zero here.
 */
final class Counters extends Repository
{
    /**
     * Counter columns per table. Table and column names are spliced in with `%i`; this list is what keeps them from
     * ever coming from input.
     *
     * @var array<string, list<string>>
     */
    private const COLUMNS = [
        TableRegistry::POSTS => ['sharesCount', 'commentCount', 'likesCount'],
        TableRegistry::PROFILES => [
            'bookmarksCount',
            'commentsCount',
            'blockedCount',
            'likesCount',
            'sharesCount',
            'followersCount',
            'followingCount',
        ],
        TableRegistry::COMMENTS => ['repliesCount', 'likesCount'],
    ];

    /**
     * Adds `$delta` (negative to decrement) to one counter of one row.
     *
     * @param string $base   Base table name.
     * @param string $column Counter column.
     * @param string $id     `_id` of the row.
     * @return bool Whether the row exists (a missing row changes nothing, like Mongo's update of no document).
     * @throws DatabaseError
     */
    public function add(string $base, string $column, string $id, int $delta): bool
    {
        $table = $this->checkedTable($base, $column);
        $wpdb = $this->db;
        $updated = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET %i = %i + %d WHERE _id = %s',
                $table,
                $column,
                $column,
                $delta,
                Guard::objectId($id)
            )
        );
        $this->failOn($updated, $table, 'update a counter of');

        return 1 === $updated;
    }

    /**
     * Current value of one counter, or null when the row does not exist.
     *
     * @throws DatabaseError
     */
    public function value(string $base, string $column, string $id): ?int
    {
        $table = $this->checkedTable($base, $column);
        $wpdb = $this->db;
        $value = $wpdb->get_var(
            $wpdb->prepare('SELECT %i FROM %i WHERE _id = %s', $column, $table, Guard::objectId($id))
        );
        $this->failOn(true, $table, 'read a counter of');

        return null === $value ? null : (int) $value;
    }

    /**
     * @throws InvalidArgumentException When the pair is not a known counter.
     */
    private function checkedTable(string $base, string $column): string
    {
        if (!in_array($column, self::COLUMNS[$base] ?? [], true)) {
            $message = sprintf('%1$s.%2$s is not a counter.', $base, $column);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A programming error, never output.
            throw new InvalidArgumentException($message);
        }

        return $this->table($base);
    }
}
// phpcs:enable
