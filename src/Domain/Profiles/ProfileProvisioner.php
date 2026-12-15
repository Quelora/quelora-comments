<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Closure;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileSettings;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * The original `Profile.ensureProfileExists` for a WordPress user (specs/data-model.md §4.4): the profile is created
 * on the user's first interaction (comment, reply, like or share), and every later interaction refreshes
 * `lastActivityDate` and, unless the member chose their own picture, the avatar.
 *
 * There is no lock and no transaction: two first interactions of the same user can race, and the unique indexes
 * decide. The loser's insert hits `author` (or `wp_user_id`) and returns the winner's profile; a collision on `name`
 * (two new members with the same handle) generates another name and inserts again.
 */
final class ProfileProvisioner
{
    /**
     * Inserts retried after a `name` collision (specs/data-model.md §4.3: the original surfaced the error instead).
     */
    private const NAME_RETRIES = 3;

    /** @var Closure(): string */
    private Closure $interfaceLanguage;

    /**
     * @param ProfileRepository       $profiles          Profile storage.
     * @param UserProfiles            $users             Finds the profile of a user.
     * @param UniqueNameGenerator     $names             The original handle generator.
     * @param PicturePolicy           $pictures          Keeps pictures the member chose.
     * @param ObjectIdGenerator       $ids               `_id` source.
     * @param Clock                   $clock             Time of the stored dates.
     * @param Closure(): string       $interfaceLanguage The interface language of a new profile (InterfaceLanguage).
     */
    public function __construct(
        private ProfileRepository $profiles,
        private UserProfiles $users,
        private UniqueNameGenerator $names,
        private PicturePolicy $pictures,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $interfaceLanguage
    ) {
        $this->interfaceLanguage = $interfaceLanguage;
    }

    /**
     * The user's profile, created when missing and refreshed otherwise.
     *
     * A profile marked deleted is returned as stored: whether a deleted profile may act is the caller's decision
     * (the original never checks `isDeleted` here).
     *
     * @throws DuplicateRow  When `name` still collides after the retries.
     * @throws DatabaseError
     */
    public function ensure(UserIdentity $user): ProfileRecord
    {
        $existing = $this->users->find($user->userId);
        if (null !== $existing) {
            return $existing->isDeleted ? $existing : $this->refresh($existing, $user);
        }

        for ($attempt = 0;; $attempt++) {
            $profile = $this->newProfile($user);
            try {
                $this->profiles->insert($profile);

                return $profile;
            } catch (DuplicateRow $duplicate) {
                if ('name' === $duplicate->key() && $attempt < self::NAME_RETRIES) {
                    continue;
                }
                if ('name' === $duplicate->key()) {
                    throw $duplicate;
                }
                // `author` or `wp_user_id`: another request created the profile between the lookup and the insert.
                $winner = $this->users->find($user->userId) ?? $this->profiles->findByAuthor($user->author);
                if (null === $winner) {
                    throw $duplicate;
                }

                return $winner;
            }
        }
    }

    /**
     * The interaction branch of `ensureProfileExists` on an existing profile.
     *
     * @throws DatabaseError
     */
    private function refresh(ProfileRecord $profile, UserIdentity $user): ProfileRecord
    {
        $picture = $this->pictures->resolve($profile->picture, $user->picture);
        if ($picture !== $profile->picture) {
            $this->profiles->replacePicture($profile->id, $picture);
        }
        $this->profiles->recordActivity($profile->id);
        if (null === $profile->wpUserId) {
            $this->link($profile, $user->userId);
        }

        $refreshed = $this->profiles->findById($profile->id);
        if (null === $refreshed) {
            // Deleted by another request in between; nothing sensible to return.
            throw new RowNotFound('Profile not found');
        }

        return $refreshed;
    }

    /**
     * Links a profile found by `author`, so later lookups use `wp_user_id`.
     *
     * @throws DatabaseError
     */
    private function link(ProfileRecord $profile, int $userId): void
    {
        try {
            $this->profiles->linkWpUser($profile->id, $userId);
        } catch (DuplicateRow) {
            // Another request linked a profile to this user first; this one stays as it was.
        }
    }

    /**
     * The row `ensureProfileExists` creates: identity from the account, a generated handle, the site's interface
     * language (decision D74), every other column at its default.
     *
     * @throws DatabaseError
     */
    private function newProfile(UserIdentity $user): ProfileRecord
    {
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());

        return new ProfileRecord(
            id: $this->ids->generate(),
            author: $user->author,
            name: $this->names->generate($user->email, $user->fullName()),
            lastActivityDate: $now,
            trustLastCalc: $now,
            lastActivityViewed: $now,
            createdAt: $now,
            updatedAt: $now,
            givenName: $user->givenName,
            familyName: $user->familyName,
            email: $user->email,
            picture: $user->picture,
            locale: $user->locale,
            wpUserId: $user->userId,
            settings: new ProfileSettings(interfaceDefaultLanguage: ($this->interfaceLanguage)())
        );
    }
}
