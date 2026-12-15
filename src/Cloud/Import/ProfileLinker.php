<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use WP_Error;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the import links the plugin's own rows, in batches, uncached.

/**
 * Links imported profiles to WordPress users (specs/migration-format.md "Import", step 5), in this order:
 *
 * 1. `author` is `sha256(<user id>)` of an existing user (identifiers.md): that user.
 * 2. An existing user has the profile's e-mail: that user (the profile keeps its `author`; the plugin finds a user's
 *    profile by `wp_user_id` first, UserProfiles), unless the user may manage the site or moderate comments: an
 *    e-mail in a package proves nothing, and such a user would take over the profile's history and standing. The
 *    profile then stays unlinked and is reported as `email_taken`.
 * 3. Otherwise, when the administrator chose to (or registration is open), a new user: role `subscriber`, login from
 *    the profile's `name`, the profile's e-mail and a random password, no e-mail sent (the member signs in through
 *    "Lost your password"). A profile without a valid e-mail, deleted, or whose e-mail belongs to an account that
 *    another profile already has stays unlinked (`wp_user_id` NULL: read-only history) and is reported.
 *
 * A profile already linked keeps its user; a user is never given two profiles (`wp_user_id` is unique).
 *
 * @phpstan-type ProfileRow array{_id: string, author: string, name: string, email: string|null,
 *     given_name: string|null, family_name: string|null, isDeleted: bool, wp_user_id: int|null}
 */
final class ProfileLinker
{
    public const LINKED = 'linked';

    public const BY_AUTHOR = 'author';

    public const BY_EMAIL = 'email';

    public const CREATED = 'created';

    /** Unlinked: the administrator chose not to create accounts. */
    public const NO_ACCOUNT = 'no_account';

    public const NO_EMAIL = 'no_email';

    public const DELETED = 'deleted';

    public const EMAIL_TAKEN = 'email_taken';

    public const USER_ERROR = 'user_error';

    public function __construct(
        private wpdb $db,
        private TableRegistry $tables,
        private ImportingUsers $importing
    ) {
    }

    /**
     * Links the profiles, in order, stopping after `$maxCreated` new accounts (creating one hashes a password, the
     * slow part); returns how many profiles it went through and what became of each.
     *
     * @param list<string> $profileIds The package's profiles, in its order.
     * @param bool         $create     Whether rule 3 creates accounts.
     * @return array{processed: int, outcomes: list<array{id: string, name: string, outcome: string}>}
     * @throws DatabaseError
     */
    public function link(array $profileIds, bool $create, int $maxCreated): array
    {
        $rows = $this->profiles($profileIds);
        $byAuthor = $this->usersByAuthor(array_values(array_filter(array_map(
            static fn (array $row): ?string => null === $row['wp_user_id'] ? $row['author'] : null,
            $rows
        ))));
        $byEmail = $this->usersByEmail(array_values(array_filter(array_map(
            static fn (array $row): ?string => null === $row['wp_user_id'] ? $row['email'] : null,
            $rows
        ))));
        $taken = $this->linkedUsers(array_merge(array_values($byAuthor), array_values($byEmail)));

        $outcomes = [];
        $created = 0;
        $processed = 0;
        foreach ($profileIds as $id) {
            $row = $rows[$id] ?? null;
            if (null === $row) {
                // Skipped when its document was read: nothing to link.
                ++$processed;
                continue;
            }
            if ($created >= $maxCreated && $create && null === $row['wp_user_id']) {
                break;
            }
            ++$processed;
            $outcome = $this->linkOne($row, $byAuthor, $byEmail, $taken, $create, $created);
            $outcomes[] = ['id' => $id, 'name' => $row['name'], 'outcome' => $outcome];
        }

        return ['processed' => $processed, 'outcomes' => $outcomes];
    }

    /**
     * @param ProfileRow $row
     * @param array<string, int> $byAuthor Users by the `author` of their id.
     * @param array<string, int> $byEmail  Users by lowercase e-mail.
     * @param array<int, true>   $taken    Users that already have a profile.
     * @throws DatabaseError
     */
    private function linkOne(
        array $row,
        array $byAuthor,
        array $byEmail,
        array &$taken,
        bool $create,
        int &$created
    ): string {
        if (null !== $row['wp_user_id']) {
            return self::LINKED;
        }
        if ($row['isDeleted']) {
            return self::DELETED;
        }
        $user = $byAuthor[$row['author']] ?? null;
        if (null !== $user && !isset($taken[$user]) && $this->setUser($row['_id'], $user)) {
            $taken[$user] = true;

            return self::BY_AUTHOR;
        }
        $email = null === $row['email'] ? '' : strtolower($row['email']);
        $user = '' === $email ? null : ($byEmail[$email] ?? null);
        if (null !== $user) {
            if (!isset($taken[$user]) && !self::privileged($user) && $this->setUser($row['_id'], $user)) {
                $taken[$user] = true;

                return self::BY_EMAIL;
            }

            return self::EMAIL_TAKEN;
        }
        if (!$create) {
            return self::NO_ACCOUNT;
        }
        if ('' === $email || !is_email($email)) {
            return self::NO_EMAIL;
        }
        if (false !== email_exists($email)) {
            return self::EMAIL_TAKEN;
        }
        $user = $this->createUser($row, $email);
        if (null === $user) {
            return self::USER_ERROR;
        }
        ++$created;
        $taken[$user] = true;

        return $this->setUser($row['_id'], $user) ? self::CREATED : self::USER_ERROR;
    }

    /**
     * Whether a user may manage the site or moderate comments (never linked by e-mail).
     */
    private static function privileged(int $user): bool
    {
        return user_can($user, 'manage_options') || user_can($user, 'moderate_comments');
    }

    /**
     * A new subscriber for the profile; null when WordPress refuses it.
     *
     * @param array{name: string, given_name: string|null, family_name: string|null} $row
     */
    private function createUser(array $row, string $email): ?int
    {
        $base = sanitize_user($row['name'], true);
        $base = '' === $base ? 'member' : $base;
        $login = $base;
        for ($suffix = 2; false !== username_exists($login) && $suffix < 100; ++$suffix) {
            $login = $base . '-' . $suffix;
        }
        $display = trim((string) $row['given_name'] . ' ' . (string) $row['family_name']);
        $user = $this->importing->run(static fn () => wp_insert_user([
            'user_login' => $login,
            'user_email' => $email,
            'user_pass' => wp_generate_password(32, true, true),
            'role' => 'subscriber',
            'first_name' => (string) $row['given_name'],
            'last_name' => (string) $row['family_name'],
            'display_name' => '' === $display ? $row['name'] : $display,
            'nickname' => $row['name'],
        ]));

        return $user instanceof WP_Error || $user <= 0 ? null : $user;
    }

    /**
     * Sets a profile's user unless it has one; whether it did.
     *
     * @throws DatabaseError
     */
    private function setUser(string $profileId, int $userId): bool
    {
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        $result = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET wp_user_id = %d WHERE _id = %s AND wp_user_id IS NULL',
            $this->tables->name(TableRegistry::PROFILES),
            $userId,
            $profileId
        ));
        $wpdb->suppress_errors($suppressed);
        if (false === $result && !str_starts_with($wpdb->last_error, 'Duplicate entry')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError('Could not link an imported profile: ' . $wpdb->last_error);
        }

        return 1 === $result;
    }

    /**
     * The profiles' rows by `_id`.
     *
     * @param list<string> $ids
     * @return array<string, ProfileRow>
     * @throws DatabaseError
     */
    private function profiles(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT _id, author, name, email, given_name, family_name, isDeleted, wp_user_id FROM %i WHERE _id IN ('
                . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                array_merge([$this->tables->name(TableRegistry::PROFILES)], $ids)
            ),
            ARRAY_A
        );
        $this->failOnError();
        $byId = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $byId[(string) $row['_id']] = [
                '_id' => (string) $row['_id'],
                'author' => (string) $row['author'],
                'name' => (string) $row['name'],
                'email' => null === $row['email'] ? null : (string) $row['email'],
                'given_name' => null === $row['given_name'] ? null : (string) $row['given_name'],
                'family_name' => null === $row['family_name'] ? null : (string) $row['family_name'],
                'isDeleted' => '1' === (string) $row['isDeleted'],
                'wp_user_id' => null === $row['wp_user_id'] ? null : (int) $row['wp_user_id'],
            ];
        }

        return $byId;
    }

    /**
     * The users whose `sha256(<id>)` is one of the authors, by author: MySQL computes the digests, so no map of every
     * user is built in PHP.
     *
     * @param list<string> $authors
     * @return array<string, int>
     * @throws DatabaseError
     */
    private function usersByAuthor(array $authors): array
    {
        $authors = array_values(array_unique(array_filter(
            $authors,
            static fn (string $author): bool => 1 === preg_match('/^[0-9a-f]{64}$/D', $author)
        )));
        if ([] === $authors) {
            return [];
        }
        $wpdb = $this->db;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT ID FROM %i WHERE SHA2(CAST(ID AS CHAR), 256) IN ('
            . implode(', ', array_fill(0, count($authors), '%s')) . ')',
            array_merge([$wpdb->users], $authors)
        ));
        $this->failOnError();
        $users = [];
        foreach ($ids as $id) {
            $users[hash('sha256', (string) (int) $id)] = (int) $id;
        }

        return $users;
    }

    /**
     * The users with one of the e-mails, by lowercase e-mail.
     *
     * @param list<string> $emails
     * @return array<string, int>
     * @throws DatabaseError
     */
    private function usersByEmail(array $emails): array
    {
        $emails = array_values(array_unique(array_map('strtolower', array_filter($emails))));
        if ([] === $emails) {
            return [];
        }
        $wpdb = $this->db;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ID, user_email FROM %i WHERE user_email IN ('
                . implode(', ', array_fill(0, count($emails), '%s')) . ') ORDER BY ID',
                array_merge([$wpdb->users], $emails)
            ),
            ARRAY_A
        );
        $this->failOnError();
        $users = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $users[strtolower((string) $row['user_email'])] ??= (int) $row['ID'];
        }

        return $users;
    }

    /**
     * Which of the users already have a profile.
     *
     * @param list<int> $users
     * @return array<int, true>
     * @throws DatabaseError
     */
    private function linkedUsers(array $users): array
    {
        $users = array_values(array_unique($users));
        if ([] === $users) {
            return [];
        }
        $wpdb = $this->db;
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT wp_user_id FROM %i WHERE wp_user_id IN (' . implode(', ', array_fill(0, count($users), '%d')) . ')',
            array_merge([$this->tables->name(TableRegistry::PROFILES)], $users)
        ));
        $this->failOnError();

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * @throws DatabaseError
     */
    private function failOnError(): void
    {
        if ('' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the job log keeps it.
            throw new DatabaseError('Could not link the imported profiles: ' . $this->db->last_error);
        }
    }
}
