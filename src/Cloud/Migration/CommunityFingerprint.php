<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\QueryError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry as T;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use wpdb;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the messages name a table, never output.

/**
 * A digest of everything the migration package carries (specs/migration-format.md "Package layout"), so the switch
 * to cloud mode can tell whether the community data changed after its export started (`export_outdated`,
 * specs/cloud-mode.md §6.5), and a test can prove that cloud mode writes none of it (D96).
 *
 * - Every exported table but the posts: its `CHECKSUM TABLE` (MySQL and MariaDB compute it over every row; one read
 *   of the table, so it is run only by the migration's actions, never by a page view or a widget route).
 * - The posts that existed before `$since`: their `_id`, `config` (the per-post settings) and trash state. The posts
 *   WordPress publishes afterwards are only the entity map (D96), which the cloud receives through the switch's
 *   backfill; their counters follow the other tables.
 * - The options `client.json` is built from: the site settings, the comment defaults and the description.
 *
 * The infrastructure tables (jobs, native import map, rate events) are local-only and not part of it.
 */
final class CommunityFingerprint
{
    /** The exported tables whose every row and column is in the package. */
    private const TABLES = [
        T::PROFILES,
        T::COMMENTS,
        T::COMMENT_TRANSLATES,
        T::PROFILE_LIKES,
        T::PROFILE_BOOKMARKS,
        T::PROFILE_SHARES,
        T::PROFILE_BLOCKS,
        T::REPORTS,
        T::REPORT_ENTRIES,
        T::ACTIVITIES,
        T::PROFILE_FOLLOWERS,
        T::PROFILE_FOLLOW_REQUESTS,
    ];

    /** The options of `client.json`. */
    private const OPTIONS = [OptionNames::SETTINGS, OptionNames::POST_CONFIG, OptionNames::DESCRIPTION];

    public function __construct(private wpdb $db, private T $tables, private OptionStore $options)
    {
    }

    /**
     * The digest (64 hex) of the community data, leaving out the posts created at or after `$since`.
     *
     * @param int $since Epoch milliseconds: when the export started.
     * @throws DatabaseError When a table cannot be read.
     */
    public function of(int $since): string
    {
        $wpdb = $this->db;
        $parts = [];
        foreach (self::TABLES as $base) {
            $table = $this->tables->name($base);
            $row = $this->row($wpdb->prepare('CHECKSUM TABLE %i', $table), $table);
            $parts[$base] = (string) ($row['Checksum'] ?? '');
        }
        $table = $this->tables->name(T::POSTS);
        $row = $this->row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(CONCAT_WS(%s, _id, config, deletion_status))), 0) AS h'
                . ' FROM %i WHERE created_at < %s',
                '|',
                $table,
                SqlDateTime::fromMilliseconds($since)
            ),
            $table
        );
        $parts[T::POSTS] = ($row['n'] ?? '') . ':' . ($row['h'] ?? '');
        foreach (self::OPTIONS as $name) {
            $this->options->forget($name);
            $parts[$name] = $this->options->get($name);
        }

        return hash('sha256', (string) json_encode($parts, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The one row a prepared statement answers.
     *
     * @return array<string, mixed>
     * @throws DatabaseError When the statement failed.
     */
    private function row(string $sql, string $table): array
    {
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared by of().
        $row = $wpdb->get_row($sql, ARRAY_A);
        if (!is_array($row) || '' !== $wpdb->last_error) {
            throw QueryError::from($table, 'read', $wpdb->last_error);
        }

        return $row;
    }
}
