<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use WP_User;

/**
 * Finds the member of a personal data request: the e-mail address names a WordPress account, and the account its
 * profile (UserProfiles: the `wp_user_id` link, or the `author` derived from the account id).
 *
 * Nothing else is matched on the address. Guests' comments imported from WordPress belong to a shared placeholder
 * and hold none of their data (WordPress's own comment tools cover `wp_comments`), and an erased profile no longer
 * has an e-mail address or an `author` that leads back to the account.
 */
final class MemberLookup
{
    /**
     * @param UserProfiles $profiles Finds the profile of an account.
     */
    public function __construct(private UserProfiles $profiles)
    {
    }

    /**
     * The member with this e-mail address, or null when no account or no profile matches.
     *
     * @throws DatabaseError
     */
    public function byEmail(string $email): ?Member
    {
        $user = get_user_by('email', $email);
        if (!$user instanceof WP_User || $user->ID <= 0) {
            return null;
        }
        $profile = $this->profiles->find($user->ID);

        return null === $profile ? null : new Member($user->ID, $profile);
    }
}
