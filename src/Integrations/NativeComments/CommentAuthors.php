<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Quelora\Comments\Domain\Profiles\ProfileProvisioner;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The profile an imported comment belongs to (stage 4.8).
 *
 * - A comment by a registered user belongs to that user's profile. A user who never interacted gets one now, created
 *   exactly as on their first interaction (ProfileProvisioner, `ensureProfileExists`); an existing profile is used as
 *   stored, without the activity refresh of an interaction (an import is not the member's activity).
 * - A comment by a guest, or by a user whose account no longer exists and who never had a profile, belongs to the
 *   placeholder (GuestProfile).
 *
 * Profiles are remembered until forget(), so a batch looks each author up once.
 */
final class CommentAuthors
{
    /** @var array<int, ProfileRecord> */
    private array $members = [];

    private ?ProfileRecord $guest = null;

    /**
     * @param UserProfiles       $owners      The profile of an account.
     * @param WordPressUsers     $users       The WordPress accounts.
     * @param ProfileProvisioner $provisioner Creates a member's profile.
     * @param GuestProfile       $guests      The placeholder of guests.
     */
    public function __construct(
        private UserProfiles $owners,
        private WordPressUsers $users,
        private ProfileProvisioner $provisioner,
        private GuestProfile $guests
    ) {
    }

    /**
     * The profile of the author of a comment with this `user_id` (0 for a guest).
     *
     * @throws DuplicateRow  When a new profile's handle still collides after the retries.
     * @throws DatabaseError
     */
    public function of(int $userId): ProfileRecord
    {
        if ($userId > 0) {
            $member = $this->members[$userId] ?? $this->member($userId);
            if (null !== $member) {
                return $this->members[$userId] = $member;
            }
        }

        return $this->guest ??= $this->guests->profile();
    }

    /**
     * Forgets the profiles looked up so far (between batches, so a long run does not hold every author).
     */
    public function forget(): void
    {
        $this->members = [];
        $this->guest = null;
    }

    /**
     * The member's profile, created when the account exists and has none; null when neither exists.
     *
     * @throws DuplicateRow
     * @throws DatabaseError
     */
    private function member(int $userId): ?ProfileRecord
    {
        $profile = $this->owners->find($userId);
        if (null !== $profile) {
            return $profile;
        }
        $identity = $this->users->identity($userId);

        return null === $identity ? null : $this->provisioner->ensure($identity);
    }
}
