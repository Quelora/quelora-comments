<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;

/**
 * Keeps a profile's names, e-mail and avatar in step with the WordPress account when the account changes
 * (`profile_update`), the local counterpart of the original plugin's user sync, which pushed the same fields to the
 * cloud on that hook.
 *
 * Only an existing profile is updated: profiles are created on first interaction, not for every account. The
 * handle (`name`) is never regenerated, and a picture the member chose in the widget is kept.
 */
final class ProfileSync
{
    /**
     * @param ProfileRepository $profiles Profile storage.
     * @param UserProfiles      $users    Finds the profile of a user.
     * @param PicturePolicy     $pictures Keeps pictures the member chose.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private UserProfiles $users,
        private PicturePolicy $pictures
    ) {
    }

    /**
     * Copies the account's identity fields to its profile; returns the profile as stored afterwards, or null when
     * the user has none (or it was deleted).
     *
     * @throws DatabaseError
     */
    public function update(UserIdentity $user): ?ProfileRecord
    {
        $profile = $this->users->find($user->userId);
        if (null === $profile || $profile->isDeleted) {
            return null;
        }

        $picture = $this->pictures->resolve($profile->picture, $user->picture);
        $unchanged = $profile->givenName === $user->givenName
            && $profile->familyName === $user->familyName
            && $profile->email === $user->email
            && $profile->picture === $picture;
        // An unchanged account leaves `updated_at` alone: it marks changes the member can see.
        if ($unchanged) {
            return $profile;
        }

        $this->profiles->updateIdentity($profile->id, $user->givenName, $user->familyName, $user->email, $picture);

        return $this->profiles->findById($profile->id);
    }
}
