<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;

/**
 * Handles the deletion of a WordPress account: its profile is soft-deleted (`isDeleted`, the original's flag, which
 * takes a profile out of searches and suggestions) and its personal data is removed.
 *
 * The row itself stays, as the original never deletes profiles: comments, reports about the member and counters
 * reference its `_id` and `author`. The member's relations are removed afterwards (ProfileRelationsEraseJob,
 * decision D107). The handle is replaced too, because the generator derives it from the e-mail address; the
 * replacement comes from the same generator with no e-mail and no name (`user`, then `user` + 4 digits). Images the
 * member uploaded are deleted with the URLs that pointed to them.
 */
final class ProfileEraser
{
    /**
     * Updates retried after a `name` collision, as for inserts.
     */
    private const NAME_RETRIES = 3;

    /**
     * @param ProfileRepository   $profiles Profile storage.
     * @param UserProfiles        $users    Finds the profile of a user.
     * @param UniqueNameGenerator $names    The original handle generator.
     * @param ImageStore          $images   The member's uploaded images.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private UserProfiles $users,
        private UniqueNameGenerator $names,
        private ImageStore $images
    ) {
    }

    /**
     * Marks the profile of a deleted user deleted and anonymous; returns it as stored afterwards, or null when the
     * user had none. A profile already deleted is left as it is.
     *
     * @throws DuplicateRow  When the replacement handle still collides after the retries.
     * @throws DatabaseError
     */
    public function eraseForDeletedUser(int $userId): ?ProfileRecord
    {
        $profile = $this->users->find($userId);
        if (null === $profile) {
            return null;
        }
        if ($profile->isDeleted) {
            return $profile;
        }

        for ($attempt = 0;; $attempt++) {
            try {
                $this->profiles->markDeleted($profile->id, $this->names->generate(null, null));
                break;
            } catch (DuplicateRow $duplicate) {
                if ('name' !== $duplicate->key() || $attempt >= self::NAME_RETRIES) {
                    throw $duplicate;
                }
            }
        }
        // Only files of the plugin's upload folders are deleted; an avatar of the account is not the member's file.
        $this->images->delete($profile->picture, 'picture');
        $this->images->delete($profile->background, 'background');

        return $this->profiles->findById($profile->id);
    }
}
