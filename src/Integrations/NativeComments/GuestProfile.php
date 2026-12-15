<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Closure;
use Quelora\Comments\Domain\Profiles\UniqueNameGenerator;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * The placeholder profile that imported comments of guests belong to (stage 4.8): one per site, linked to no
 * WordPress account, so nobody can sign in as it and its comments are read-only history (decision D68: writing
 * needs an account).
 *
 * Privacy: nothing of the guests is copied into it. Their names, e-mail addresses, URLs and IP addresses stay in
 * `wp_comments`, where WordPress's own privacy tools find them by e-mail; a profile per guest name would put personal
 * data where those tools cannot find it. The placeholder shows a generic display name and receives no notification.
 *
 * Its `author` is `sha256("guest")`: not the hash of a user id (always digits) nor of an e-mail address (always has
 * an `@`), the two derivations of specs/identifiers.md, so it can never collide with a real member's profile.
 */
final class GuestProfile
{
    /**
     * `author` of the placeholder: `hash('sha256', 'guest')`.
     */
    public const AUTHOR = '84983c60f7daadc1cb8698621f802c0d9f9a3c3c295c810748fb048115c186ec';

    /**
     * The handle's base: `guest`, or `guest` and four digits when taken.
     */
    private const NAME = 'guest';

    /**
     * Inserts retried after a `name` collision.
     */
    private const NAME_RETRIES = 3;

    /** @var Closure(): string */
    private Closure $displayName;

    /** @var Closure(): string */
    private Closure $interfaceLanguage;

    /**
     * @param ProfileRepository   $profiles          Profile storage.
     * @param UniqueNameGenerator $names             The handle generator.
     * @param ObjectIdGenerator   $ids               `_id` source.
     * @param Clock               $clock             Time of the stored dates.
     * @param Closure(): string   $displayName       The placeholder's shown name (translated "Guest").
     * @param Closure(): string   $interfaceLanguage The interface language of a new profile (decision D74).
     */
    public function __construct(
        private ProfileRepository $profiles,
        private UniqueNameGenerator $names,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $displayName,
        Closure $interfaceLanguage
    ) {
        $this->displayName = $displayName;
        $this->interfaceLanguage = $interfaceLanguage;
    }

    /**
     * The placeholder, created on first use.
     *
     * @throws DuplicateRow  When `name` still collides after the retries.
     * @throws DatabaseError
     */
    public function profile(): ProfileRecord
    {
        $existing = $this->profiles->findByAuthor(self::AUTHOR);
        if (null !== $existing) {
            return $existing;
        }
        for ($attempt = 0;; $attempt++) {
            $profile = $this->newProfile();
            try {
                $this->profiles->insert($profile);

                return $profile;
            } catch (DuplicateRow $duplicate) {
                if ('name' === $duplicate->key() && $attempt < self::NAME_RETRIES) {
                    continue;
                }
                // `author`: another run created it between the lookup and the insert.
                $winner = 'author' === $duplicate->key() ? $this->profiles->findByAuthor(self::AUTHOR) : null;
                if (null === $winner) {
                    throw $duplicate;
                }

                return $winner;
            }
        }
    }

    /**
     * The placeholder row: a handle, the display name, no account, no picture, notifications off.
     *
     * @throws DatabaseError
     */
    private function newProfile(): ProfileRecord
    {
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());

        return new ProfileRecord(
            id: $this->ids->generate(),
            author: self::AUTHOR,
            name: $this->names->generate(null, self::NAME),
            lastActivityDate: $now,
            trustLastCalc: $now,
            lastActivityViewed: $now,
            createdAt: $now,
            updatedAt: $now,
            givenName: ($this->displayName)(),
            settings: new ProfileSettings(
                notificationsWeb: false,
                notificationsEmail: false,
                notificationsPush: false,
                notificationsNewFollowers: false,
                notificationsPostLikes: false,
                notificationsComments: false,
                notificationsNewPost: false,
                interfaceDefaultLanguage: ($this->interfaceLanguage)()
            )
        );
    }
}
