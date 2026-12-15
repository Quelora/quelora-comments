<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The profile behind an authenticated write: `ensureProfileExists` for the token's WordPress user, which creates
 * the profile on the user's first interaction (specs/data-model.md §4.4).
 */
final class Actors
{
    /**
     * @param WordPressUsers     $users       The WordPress accounts.
     * @param ProfileProvisioner $provisioner Creates and refreshes profiles.
     */
    public function __construct(private WordPressUsers $users, private ProfileProvisioner $provisioner)
    {
    }

    /**
     * The user's profile, created when missing; null when the account no longer exists.
     *
     * @throws DuplicateRow
     * @throws DatabaseError
     */
    public function ensure(AuthenticatedUser $user): ?ProfileRecord
    {
        $identity = $this->users->identity($user->userId);

        return null === $identity ? null : $this->provisioner->ensure($identity);
    }
}
