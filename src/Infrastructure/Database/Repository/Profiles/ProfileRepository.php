<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Profiles;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Guard;
use Quelora\Comments\Infrastructure\Database\Repository\Repository;
use Quelora\Comments\Infrastructure\Database\Repository\SearchText;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own table; caching is the domain layer's choice.

/**
 * `quelora_profiles`: rows, lookups, the `updateSettings` static and the single-row updates of the profiles domain
 * (specs/data-model.md §4).
 *
 * Creating a profile for a WordPress user (`ensureProfileExists`, `generateUniqueName`) belongs to the profiles
 * domain (src/Domain/Profiles): it relies on the DuplicateRow this class throws for `author` and `name`. Profile
 * counters are changed only by the relation repositories, in the transaction of the row that causes the change.
 */
final class ProfileRepository extends Repository
{
    /**
     * The `name` validator of the original schema.
     */
    private const NAME_PATTERN = '/^[a-zA-Z0-9]{3,15}$/D';

    /**
     * Columns that hold an uploaded image URL.
     *
     * @var list<string>
     */
    public const IMAGE_COLUMNS = ['picture', 'background'];

    /**
     * @param wpdb          $db     WordPress database access.
     * @param TableRegistry $tables Table names of the current site.
     * @param Clock         $clock  Time source for stored dates.
     */
    public function __construct(wpdb $db, TableRegistry $tables, private Clock $clock)
    {
        parent::__construct($db, $tables);
    }

    /**
     * Stores a new profile.
     *
     * @throws InvalidArgumentException When `name` or `trust_level` fails the original schema's validators.
     * @throws DuplicateRow  On `PRIMARY`, `author` (the profile exists: a lost race), `name` (generate another name)
     *                       or `wp_user_id`.
     * @throws DatabaseError
     */
    public function insert(ProfileRecord $profile): void
    {
        self::assertValidName($profile->name);
        if ($profile->trustLevel < 0 || $profile->trustLevel > 5) {
            throw new InvalidArgumentException('A trust level is between 0 and 5.');
        }

        $this->insertRow(TableRegistry::PROFILES, array_merge(
            [
                '_id' => $profile->id,
                'author' => $profile->author,
                'name' => $profile->name,
                'given_name' => $profile->givenName,
                'family_name' => $profile->familyName,
                'email' => $profile->email,
                'picture' => $profile->picture,
                'background' => $profile->background,
                'locale' => $profile->locale,
                'bookmarksCount' => $profile->bookmarksCount,
                'commentsCount' => $profile->commentsCount,
                'followersCount' => $profile->followersCount,
                'followingCount' => $profile->followingCount,
                'blockedCount' => $profile->blockedCount,
                'likesCount' => $profile->likesCount,
                'sharesCount' => $profile->sharesCount,
                'isBanned' => $profile->isBanned,
                'isDeleted' => $profile->isDeleted,
                'isVerified' => $profile->isVerified,
                'lastActivityDate' => $profile->lastActivityDate,
                'trust_score' => $profile->trustScore,
                'trust_level' => $profile->trustLevel,
                'trust_last_calc' => $profile->trustLastCalc,
                'lastActivityViewed' => $profile->lastActivityViewed,
                'created_at' => $profile->createdAt,
                'updated_at' => $profile->updatedAt,
                'wp_user_id' => $profile->wpUserId,
            ],
            $profile->settings->toColumns()
        ));
    }

    /**
     * @throws DatabaseError
     */
    public function findById(string $id): ?ProfileRecord
    {
        return $this->findBy('_id', Guard::objectId($id));
    }

    /**
     * The profiles with these ids, by id; missing ones are absent (the authors of a page of comments, the likers of
     * a post).
     *
     * @param list<string> $ids Queried in chunks of MAX_PAGE.
     * @return array<string, ProfileRecord>
     * @throws DatabaseError
     */
    public function findByIds(array $ids): array
    {
        $table = $this->table(TableRegistry::PROFILES);
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::MAX_PAGE) as $chunk) {
            $chunk = array_map([Guard::class, 'objectId'], $chunk);
            $wpdb = $this->db;
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE _id IN (' . implode(', ', array_fill(0, count($chunk), '%s')) . ')',
                    array_merge([$table], $chunk)
                ),
                ARRAY_A
            );
            foreach ($this->allRows($rows, $table) as $row) {
                $profile = ProfileRecord::fromRow($row);
                $found[$profile->id] = $profile;
            }
        }

        return $found;
    }

    /**
     * The profile of an identity hash (byte-wise comparison: the column is binary).
     *
     * @throws DatabaseError
     */
    public function findByAuthor(string $author): ?ProfileRecord
    {
        return $this->findBy('author', $author);
    }

    /**
     * The profile with exactly this `name` (case-sensitive, as in Mongo).
     *
     * @throws DatabaseError
     */
    public function findByName(string $name): ?ProfileRecord
    {
        return $this->findBy('name', $name);
    }

    /**
     * @throws DatabaseError
     */
    public function findByWpUserId(int $wpUserId): ?ProfileRecord
    {
        $table = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE wp_user_id = %d', $table, $wpUserId), ARRAY_A);
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ProfileRecord::fromRow($row);
    }

    /**
     * Whether any profile uses the name (the check of `generateUniqueName`, specs/data-model.md §4.3).
     *
     * @throws DatabaseError
     */
    public function nameExists(string $name): bool
    {
        $table = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $found = $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE name = %s LIMIT 1', $table, $name));
        $this->failOn(true, $table, 'read from');

        return null !== $found;
    }

    /**
     * `lastActivityDate = now`, which `ensureProfileExists` does on every interaction. Returns whether the profile
     * exists.
     *
     * @throws DatabaseError
     */
    public function recordActivity(string $id): bool
    {
        return $this->updateRow(TableRegistry::PROFILES, $id, ['lastActivityDate' => $this->now()]);
    }

    /**
     * Replaces the avatar (`ensureProfileExists` refreshing it from the identity provider) and sets `updated_at`.
     * Returns whether the profile exists.
     *
     * @throws DatabaseError
     */
    public function replacePicture(string $id, ?string $picture): bool
    {
        return $this->updateRow(TableRegistry::PROFILES, $id, ['picture' => $picture, 'updated_at' => $this->now()]);
    }

    /**
     * Replaces the identity fields that follow the WordPress account (names, e-mail, avatar) and sets `updated_at`.
     * Returns whether the profile exists.
     *
     * @throws DatabaseError
     */
    public function updateIdentity(
        string $id,
        ?string $givenName,
        ?string $familyName,
        ?string $email,
        ?string $picture
    ): bool {
        return $this->updateRow(TableRegistry::PROFILES, $id, [
            'given_name' => $givenName,
            'family_name' => $familyName,
            'email' => $email,
            'picture' => $picture,
            'updated_at' => $this->now(),
        ]);
    }

    /**
     * The member's own edit of the public fields (`updateProfileFields`): handle and names, and `updated_at`.
     * Returns whether the profile exists.
     *
     * @throws InvalidArgumentException When the name fails the original schema's validator.
     * @throws DuplicateRow  On `name`: another profile has the handle.
     * @throws DatabaseError
     */
    public function updateFields(string $id, string $name, ?string $givenName, ?string $familyName): bool
    {
        self::assertValidName($name);

        return $this->updateRow(TableRegistry::PROFILES, $id, [
            'name' => $name,
            'given_name' => $givenName,
            'family_name' => $familyName,
            'updated_at' => $this->now(),
        ]);
    }

    /**
     * Stores the URL of an image the member uploaded (`uploadProfileMedia`) and sets `updated_at`. Returns whether
     * the profile exists.
     *
     * @param string $column `picture` or `background`.
     * @throws InvalidArgumentException For another column (a programming error).
     * @throws DatabaseError
     */
    public function replaceImage(string $id, string $column, string $url): bool
    {
        Guard::oneOf('image column', $column, self::IMAGE_COLUMNS);

        return $this->updateRow(TableRegistry::PROFILES, $id, [$column => $url, 'updated_at' => $this->now()]);
    }

    /**
     * Accounts a member may mention or look for (`searchNewFollowers`, decision D15): profiles that are neither
     * banned nor deleted, other than `$viewerId`, those the viewer blocked and, with `$withoutFollowed`, those the
     * viewer follows (decision D89), matching `$query` when it is not empty. A match is a `name` starting with the
     * query (case-insensitive), a word of the given or family name starting with one of the query's words
     * (FULLTEXT), or the exact `author`; handle matches rank first, then the most followed and the most recently
     * active.
     *
     * Any text is a valid query. The words reach the FULLTEXT search hex-encoded (SearchText), which an accented
     * or typographic query needs.
     *
     * @param string|null $viewerId        The searching profile, excluded with its blocks; null when it has none yet.
     * @param bool        $withoutFollowed Whether the profiles the viewer follows are left out.
     * @return list<ProfileRecord>
     * @throws DatabaseError
     */
    public function searchAccounts(?string $viewerId, string $query, int $limit, bool $withoutFollowed = false): array
    {
        $table = $this->table(TableRegistry::PROFILES);
        $viewer = null === $viewerId ? '' : Guard::objectId($viewerId);
        // A handle holds letters and digits only: other text cannot match one, and is kept out of the ASCII column.
        $prefix = 1 === preg_match('/^[a-zA-Z0-9]{1,15}$/D', $query) ? $this->db->esc_like($query) . '%' : '';
        $words = self::fulltextWords($query);
        $author = 1 === preg_match('/^[0-9a-f]{64}$/D', $query) ? $query : '';
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.*, (%s <> '' AND p.name COLLATE ascii_general_ci LIKE %s) AS handle_match
                FROM %i AS p
                WHERE p.isBanned = 0 AND p.isDeleted = 0 AND p._id <> %s
                AND NOT EXISTS (SELECT 1 FROM %i AS b WHERE b.blocker_id = %s AND b.blocked_id = p._id)
                AND (%d = 0 OR NOT EXISTS (SELECT 1 FROM %i AS f WHERE f.follower_id = %s AND f.profile_id = p._id))
                AND (%d = 1 OR (%s <> '' AND p.name COLLATE ascii_general_ci LIKE %s)
                    OR (%d = 1 AND MATCH(p.given_name, p.family_name)
                        AGAINST (CONVERT(UNHEX(%s) USING utf8mb4) IN BOOLEAN MODE))
                    OR (%s <> '' AND p.author = %s))
                ORDER BY handle_match DESC, p.followersCount DESC, p.lastActivityDate DESC, p._id DESC
                LIMIT %d",
                $prefix,
                $prefix,
                $table,
                $viewer,
                $this->table(TableRegistry::PROFILE_BLOCKS),
                $viewer,
                $withoutFollowed && '' !== $viewer ? 1 : 0,
                $this->table(TableRegistry::PROFILE_FOLLOWERS),
                $viewer,
                '' === $query ? 1 : 0,
                $prefix,
                $prefix,
                '' === $words ? 0 : 1,
                SearchText::hex($words),
                $author,
                $author,
                self::limit($limit)
            ),
            ARRAY_A
        );

        return array_map(
            static fn (array $row): ProfileRecord => ProfileRecord::fromRow($row),
            $this->allRows($rows, $table)
        );
    }

    /**
     * A boolean-mode FULLTEXT query that matches any word of the text by prefix (`ana* lopez*`), without the
     * operators the text might contain; empty when no word is left.
     */
    private static function fulltextWords(string $text): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $words) {
            return '';
        }

        return implode(' ', array_map(static fn (string $word): string => $word . '*', $words));
    }

    /**
     * Links a profile to its WordPress user (a profile found by `author` that was stored without the link).
     * Returns whether the profile exists.
     *
     * @throws DuplicateRow  On `wp_user_id`: another profile is linked to the user.
     * @throws DatabaseError
     */
    public function linkWpUser(string $id, int $wpUserId): bool
    {
        return $this->updateRow(TableRegistry::PROFILES, $id, ['wp_user_id' => $wpUserId]);
    }

    /**
     * A moderator's ban or its lifting (dashboard `banStatus`): `isBanned` and `updated_at`, as the original's
     * `save()` set them. Returns whether the profile exists.
     *
     * @throws DatabaseError
     */
    public function setBanned(string $id, bool $banned): bool
    {
        return $this->updateRow(TableRegistry::PROFILES, $id, ['isBanned' => $banned, 'updated_at' => $this->now()]);
    }

    /**
     * Marks a profile deleted and removes the personal data it holds: names, e-mail, images and locale are cleared,
     * the public handle is replaced and the link to the (deleted) WordPress user is dropped. `_id` and `author` stay,
     * so comments, likes and counters that reference the profile remain consistent. Returns whether the profile
     * exists.
     *
     * @param string $name Replacement handle, from the name generator.
     * @throws InvalidArgumentException When the name fails the original schema's validator.
     * @throws DuplicateRow  On `name`: generate another one.
     * @throws DatabaseError
     */
    public function markDeleted(string $id, string $name): bool
    {
        self::assertValidName($name);

        return $this->updateRow(TableRegistry::PROFILES, $id, [
            'isDeleted' => true,
            'name' => $name,
            'given_name' => null,
            'family_name' => null,
            'email' => null,
            'picture' => null,
            'background' => null,
            'locale' => null,
            'wp_user_id' => null,
            'updated_at' => $this->now(),
        ]);
    }

    /**
     * Personal-data erasure of a profile: what markDeleted() clears, plus a new `author` (the old one is the hash of
     * the account id, so it would still point to the person), settings replaced by `$settings`, and the activity dates
     * set to now. `_id` and the counters stay, so the rows that still reference the profile remain consistent.
     * Returns whether the profile exists.
     *
     * @param string      $name     Replacement handle, from the name generator.
     * @param string      $author   Replacement `author` (AuthorId::erased()).
     * @param int|null    $wpUserId The account link to keep (a banned member's), or null to drop it.
     * @throws InvalidArgumentException When the name fails the original schema's validator.
     * @throws DuplicateRow  On `name`: generate another one.
     * @throws DatabaseError
     */
    public function anonymize(
        string $id,
        string $name,
        string $author,
        ?int $wpUserId,
        ProfileSettings $settings
    ): bool {
        self::assertValidName($name);
        $now = $this->now();

        return $this->updateRow(TableRegistry::PROFILES, $id, array_merge([
            'isDeleted' => true,
            'author' => $author,
            'name' => $name,
            'given_name' => null,
            'family_name' => null,
            'email' => null,
            'picture' => null,
            'background' => null,
            'locale' => null,
            'wp_user_id' => $wpUserId,
            'lastActivityDate' => $now,
            'lastActivityViewed' => $now,
            'updated_at' => $now,
        ], $settings->toColumns()));
    }

    /**
     * Static `updateSettings(author, key, value)`: changes one setting and `updated_at` (and `locale` with
     * `interface.defaultLanguage`), returning the updated profile.
     *
     * @throws InvalidArgumentException With the original's message when the key or value is invalid.
     * @throws RowNotFound   `Profile not found`.
     * @throws DatabaseError
     */
    public function updateSettings(string $author, string $key, mixed $value): ProfileRecord
    {
        $change = SettingsChange::resolve($key, $value);
        $table = $this->table(TableRegistry::PROFILES);
        $now = $this->now();
        $wpdb = $this->db;

        if (is_bool($change->value)) {
            $updated = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET %i = %d, updated_at = %s WHERE author = %s',
                    $table,
                    $change->column(),
                    $change->value ? 1 : 0,
                    $now,
                    $author
                )
            );
        } elseif ($change->setsLocale()) {
            $updated = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET %i = %s, locale = %s, updated_at = %s WHERE author = %s',
                    $table,
                    $change->column(),
                    $change->value,
                    $change->value,
                    $now,
                    $author
                )
            );
        } else {
            $updated = $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET %i = %s, updated_at = %s WHERE author = %s',
                    $table,
                    $change->column(),
                    $change->value,
                    $now,
                    $author
                )
            );
        }
        $this->failOn($updated, $table, 'update settings in');

        // MySQL counts changed rows, not matched ones, so "not found" is decided by reading the row back.
        $profile = $this->findByAuthor($author);
        if (null === $profile) {
            throw new RowNotFound('Profile not found');
        }

        return $profile;
    }

    /**
     * The current time as a stored date.
     */
    private function now(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }

    /**
     * @throws InvalidArgumentException When the name fails the `name` validator of the original schema.
     */
    private static function assertValidName(string $name): void
    {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidArgumentException('A profile name is 3 to 15 letters or digits.');
        }
    }

    /**
     * @param string $column `_id`, `author` or `name` (never input).
     * @throws DatabaseError
     */
    private function findBy(string $column, string $value): ?ProfileRecord
    {
        $table = $this->table(TableRegistry::PROFILES);
        $wpdb = $this->db;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE %i = %s', $table, $column, $value), ARRAY_A);
        $row = $this->oneRow($row, $table);

        return null === $row ? null : ProfileRecord::fromRow($row);
    }
}
// phpcs:enable
