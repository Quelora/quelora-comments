<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Closure;
use Quelora\Comments\Domain\Profiles\InterfaceLanguage;
use Quelora\Comments\Extensions\Gamification\Content\Reader;
use Quelora\Comments\Extensions\Gamification\Content\ReaderLanguage;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\QueryError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Http\Input;
use wpdb;

/**
 * What the tick needs of a member's core profile (`quelora_profiles`) when it applies their events
 * (specs/gamification.md §4.4): whether it still exists, was erased, or is banned now. One primary key read per
 * member and run.
 */
final class Members
{
    /** The profile exists and may earn. */
    public const ACTIVE = 'active';

    /** The profile is banned: its grants are skipped, its revokes apply. */
    public const BANNED = 'banned';

    /** The profile no longer exists or was erased: its events are skipped. */
    public const GONE = 'gone';

    /** @var Closure(): string */
    private Closure $siteLanguage;

    /**
     * @param (Closure(): string)|null $siteLanguage The site's widget language; null for the WordPress locale's
     *                                               (InterfaceLanguage::forLocale(get_locale())).
     */
    public function __construct(private wpdb $db, private TableRegistry $tables, ?Closure $siteLanguage = null)
    {
        $this->siteLanguage = $siteLanguage ?? static fn (): string => InterfaceLanguage::forLocale(get_locale());
    }

    /**
     * The member a session token names (its `author`) and the language they read gamification texts in
     * (ReaderLanguage, specs/gamification.md §5.1): the profile `_id` as idOf() answers it, and the language from
     * the same row (the site's when there is no profile). One read by the unique `author` key.
     *
     * @throws DatabaseError
     */
    public function reader(string $author): Reader
    {
        $table = $this->tables->name(TableRegistry::PROFILES);
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT _id, isDeleted, wp_user_id, settings_interface_defaultLanguage AS setting, locale '
                . 'FROM %i WHERE author = %s',
                $table,
                $author
            ),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            $error = QueryError::from($table, 'read from', $wpdb->last_error);
            throw $error;
        }
        $site = ($this->siteLanguage)();
        if (!is_array($row)) {
            return new Reader(null, ReaderLanguage::pick(null, null, $site));
        }
        $language = ReaderLanguage::pick(
            is_string($row['setting'] ?? null) ? $row['setting'] : null,
            is_string($row['locale'] ?? null) ? $row['locale'] : null,
            $site
        );
        $gone = 1 === (int) $row['isDeleted'] || null === $row['wp_user_id'];

        return new Reader($gone ? null : (string) $row['_id'], $language);
    }

    /**
     * The profile `_id` of the member a session token names (its `author`), when the profile exists and was not
     * erased; null otherwise. One read by the unique `author` key.
     *
     * @throws DatabaseError
     */
    public function idOf(string $author): ?string
    {
        $table = $this->tables->name(TableRegistry::PROFILES);
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT _id, isDeleted, wp_user_id FROM %i WHERE author = %s', $table, $author),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            $error = QueryError::from($table, 'read from', $wpdb->last_error);
            throw $error;
        }
        if (!is_array($row) || 1 === (int) $row['isDeleted'] || null === $row['wp_user_id']) {
            return null;
        }

        return (string) $row['_id'];
    }

    /**
     * The profile `_id` of a member whose gamification stats others may read: as idOf(), and neither banned nor
     * showing their activity to nobody (`onlyme`), as the leaderboard leaves them out (security review S-25).
     *
     * @throws DatabaseError
     */
    public function publicIdOf(string $author): ?string
    {
        $table = $this->tables->name(TableRegistry::PROFILES);
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT _id, isDeleted, isBanned, wp_user_id, settings_privacy_showActivity FROM %i WHERE author = %s',
                $table,
                $author
            ),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            $error = QueryError::from($table, 'read from', $wpdb->last_error);
            throw $error;
        }
        if (
            !is_array($row) || 1 === (int) $row['isDeleted'] || 1 === (int) $row['isBanned']
            || null === $row['wp_user_id'] || 'onlyme' === $row['settings_privacy_showActivity']
        ) {
            return null;
        }

        return (string) $row['_id'];
    }

    /**
     * A member an administrator names by profile `_id` (24 hex) or `author` (specs/gamification.md §6.1), as
     * `{_id, name, picture}`, when the profile exists, was not erased and belongs to a WordPress account (the only
     * members who earn); null otherwise. One read by a unique key.
     *
     * @return array{_id: string, name: string, picture: string}|null
     * @throws DatabaseError
     */
    public function named(string $authorOrId): ?array
    {
        $table = $this->tables->name(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $id = Input::objectId($authorOrId) ?? '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT _id, name, picture, isDeleted, wp_user_id FROM %i WHERE author = %s OR _id = %s LIMIT 1',
                $table,
                $authorOrId,
                $id
            ),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            $error = QueryError::from($table, 'read from', $wpdb->last_error);
            throw $error;
        }
        if (!is_array($row) || 1 === (int) $row['isDeleted'] || null === $row['wp_user_id']) {
            return null;
        }

        return ['_id' => (string) $row['_id'], 'name' => (string) $row['name'], 'picture' => (string) $row['picture']];
    }

    /**
     * The member's state, one of the constants.
     *
     * @throws DatabaseError
     */
    public function state(string $profileId): string
    {
        $table = $this->tables->name(TableRegistry::PROFILES);
        $wpdb = $this->db;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table, read under the tick's transaction.
        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT isBanned, isDeleted, wp_user_id FROM %i WHERE _id = %s', $table, $profileId),
            ARRAY_A
        );
        if ('' !== $wpdb->last_error) {
            $error = QueryError::from($table, 'read from', $wpdb->last_error);
            throw $error;
        }
        if (!is_array($row) || 1 === (int) $row['isDeleted'] || null === $row['wp_user_id']) {
            return self::GONE;
        }

        return 1 === (int) $row['isBanned'] ? self::BANNED : self::ACTIVE;
    }
}
