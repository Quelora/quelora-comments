<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\QueryError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own tables; caching is the domain layer's choice.

/**
 * Shared plumbing of the table repositories: table names, inserts, error reporting and the profile-list cursor.
 *
 * Every query is written in the subclass, inline in `$wpdb->prepare()`, so the WordPress.DB sniffs check each one.
 * wpdb reports failures only through return values and `last_error`; these helpers turn them into exceptions, so a
 * failed write inside a transaction always rolls it back instead of being mistaken for "no row".
 */
abstract class Repository
{
    /**
     * Largest page any list query returns: every query that can grow has a hard limit (docs/conventions.md).
     */
    public const MAX_PAGE = 100;

    /**
     * @param wpdb          $db     WordPress database access.
     * @param TableRegistry $tables Table names of the current site.
     */
    public function __construct(protected wpdb $db, protected TableRegistry $tables)
    {
    }

    /**
     * Full name of a plugin table.
     */
    protected function table(string $base): string
    {
        return $this->tables->name($base);
    }

    /**
     * Inserts one row. Values are typed PHP values, converted by typed().
     *
     * Errors are not printed or logged by wpdb here: a duplicate is an expected outcome of concurrent requests and
     * becomes a DuplicateRow the caller handles; any other failure becomes a DatabaseError the caller reports.
     *
     * @param array<string, string|int|float|bool|null> $values Column => value.
     * @throws DuplicateRow  When a unique index refuses the row.
     * @throws DatabaseError When the insert fails for another reason.
     */
    protected function insertRow(string $base, array $values): void
    {
        $table = $this->table($base);
        [$data, $formats] = self::typed($values);

        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        $result = $wpdb->insert($table, $data, $formats);
        $wpdb->suppress_errors($suppressed);
        $this->failOn($result, $table, 'insert into');
    }

    /**
     * Sets columns of the row with this `_id` (Mongo `$set` semantics: other columns keep their values). Values are
     * typed as in insertRow(); null writes NULL. Returns whether the row exists.
     *
     * @param array<string, string|int|float|bool|null> $values Column => value; at least one.
     * @throws DuplicateRow  When a unique index refuses the new values.
     * @throws DatabaseError When the update fails for another reason.
     */
    protected function updateRow(string $base, string $id, array $values): bool
    {
        $table = $this->table($base);
        [$data, $formats] = self::typed($values);

        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $wpdb->last_error = '';
        $result = $wpdb->update($table, $data, ['_id' => Guard::objectId($id)], $formats, ['%s']);
        $wpdb->suppress_errors($suppressed);
        $this->failOn($result, $table, 'update');

        if (0 !== $result) {
            return true;
        }
        // MySQL counts changed rows, not matched ones: an update that changes nothing also reports 0.
        $found = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE _id = %s', $table, $id));
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * The data and formats wpdb::insert() and wpdb::update() expect, from typed values: null → NULL (wpdb ignores the
     * format of a null), int and bool → integer, float → exact decimal text (wpdb's `%f` keeps only six decimals,
     * which would flatten small ranking scores), string → string.
     *
     * @param array<string, string|int|float|bool|null> $values Column => value.
     * @return array{array<string, string|int|null>, list<string>}
     */
    private static function typed(array $values): array
    {
        $data = [];
        $formats = [];
        foreach ($values as $column => $value) {
            if (is_float($value)) {
                $data[$column] = self::decimal($value);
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

    /**
     * Throws when the last statement failed.
     *
     * @param int|bool|null $result Return value of the wpdb call (false on failure).
     * @throws DuplicateRow  When a unique index refused a write.
     * @throws DatabaseError When the statement failed for another reason.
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
     * A single row from get_row(ARRAY_A), checked for errors.
     *
     * @param mixed $row Return value of get_row().
     * @return array<string, mixed>|null
     * @throws DatabaseError
     */
    protected function oneRow(mixed $row, string $table): ?array
    {
        $this->failOn(true, $table, 'read from');

        return is_array($row) ? $row : null;
    }

    /**
     * Rows from get_results(ARRAY_A), checked for errors.
     *
     * @param mixed $rows Return value of get_results().
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    protected function allRows(mixed $rows, string $table): array
    {
        $this->failOn(true, $table, 'read from');
        if (!is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Rows of a profile list, newest first, after the row `$lastId` (the original `getMore*` paginators,
     * specs/data-model.md §4.4): `created_at < (created_at of lastId)`. Rows that share the cursor's `created_at`
     * are skipped, exactly as in the original; an unknown `lastId` gives an empty page.
     *
     * @param string      $base        Base table name.
     * @param string      $ownerColumn Column holding the owner's profile id.
     * @param string      $ownerId     The owner's profile id.
     * @param string|null $lastId      `_id` of the last row of the previous page; null for the first page.
     * @return list<array<string, mixed>>
     */
    protected function pageByOwner(
        string $base,
        string $ownerColumn,
        string $ownerId,
        ?string $lastId,
        int $limit
    ): array {
        $table = $this->table($base);
        $limit = self::limit($limit);
        $wpdb = $this->db;
        if (null === $lastId) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE %i = %s ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    $ownerColumn,
                    Guard::objectId($ownerId),
                    $limit
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE %i = %s AND created_at < (SELECT c.created_at FROM %i AS c WHERE c._id = %s)
                    ORDER BY created_at DESC, _id DESC LIMIT %d',
                    $table,
                    $ownerColumn,
                    Guard::objectId($ownerId),
                    $table,
                    Guard::objectId($lastId),
                    $limit
                ),
                ARRAY_A
            );
        }

        return $this->allRows($rows, $table);
    }

    /**
     * Rows of a profile's list of posts (shares, bookmarks: a `post_id` column), newest first, after the row
     * `$lastId` as pageByOwner() pages, keeping those whose post's title, description or type contains `$contains`
     * (ignoring case and accents, sent hex-encoded: SearchText; empty matches every row, whether the post still
     * exists or not). It replaces the original's text search on Post for the `type=shares|bookmarks` search of a
     * profile (specs/public-api.md §6).
     *
     * @param string      $base     Base table name of a list with `profile_id` and `post_id` columns.
     * @param string|null $lastId   `_id` of the last row of the previous page; null for the first page.
     * @param string      $contains Text to look for.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    protected function searchPostsOfOwner(
        string $base,
        string $ownerId,
        ?string $lastId,
        string $contains,
        int $limit
    ): array {
        $table = $this->table($base);
        $cursor = null === $lastId ? '' : Guard::objectId($lastId);
        $pattern = SearchText::contains($this->db, $contains);
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.* FROM %i AS t LEFT JOIN %i AS p ON p._id = t.post_id
                WHERE t.profile_id = %s
                AND (%s = '' OR t.created_at < (SELECT c.created_at FROM %i AS c WHERE c._id = %s))
                AND (%s = '' OR p.title LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.description LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci
                    OR p.type LIKE CONVERT(UNHEX(%s) USING utf8mb4) COLLATE utf8mb4_general_ci)
                ORDER BY t.created_at DESC, t._id DESC LIMIT %d",
                $table,
                $this->table(TableRegistry::POSTS),
                Guard::objectId($ownerId),
                $cursor,
                $table,
                $cursor,
                $pattern,
                $pattern,
                $pattern,
                $pattern,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return $this->allRows($rows, $table);
    }

    /**
     * Deletes one row by `_id`; returns whether it existed.
     *
     * @throws DatabaseError
     */
    protected function deleteById(string $base, string $id): bool
    {
        $table = $this->table($base);
        $wpdb = $this->db;
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE _id = %s', $table, Guard::objectId($id)));
        $this->failOn($deleted, $table, 'delete from');

        return 1 === $deleted;
    }

    /**
     * Clamps a requested page size to 1..MAX_PAGE.
     */
    protected static function limit(int $limit): int
    {
        return max(1, min(self::MAX_PAGE, $limit));
    }

    /**
     * JSON text of a Mongo `Mixed` object column: an empty PHP array is written as `{}`, not `[]`.
     *
     * @param array<mixed> $value
     * @throws InvalidArgumentException When the value cannot be encoded.
     */
    protected static function jsonObject(array $value): string
    {
        return [] === $value ? '{}' : self::json($value);
    }

    /**
     * JSON text of an array column (§1.2: `wp_json_encode()` with unescaped slashes and Unicode).
     *
     * @param array<mixed> $value
     * @throws InvalidArgumentException When the value cannot be encoded.
     */
    protected static function json(array $value): string
    {
        $json = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (false === $json) {
            throw new InvalidArgumentException('The value cannot be encoded as JSON.');
        }

        return $json;
    }

    /**
     * Shortest decimal text that reads back as the same double, for exact storage of `double` columns.
     *
     * @throws InvalidArgumentException For NAN and infinities, which MySQL cannot store.
     */
    public static function decimal(float $value): string
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException('A double column cannot store NAN or infinity.');
        }

        // var_export() honours serialize_precision (-1: shortest round-trip form), unlike a string cast.
        return var_export($value, true);
    }
}
// phpcs:enable
