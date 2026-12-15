<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Id\AuthorId;

/**
 * Finds the profile of a WordPress user.
 *
 * The link is `wp_user_id` (specs/identifiers.md, "User author"): a profile imported from the cloud keeps its own
 * `author`, which may be `sha256(email)`. A profile stored without the link but with the author the plugin derives
 * for the user (`sha256(user id)`, as the original plugin's SSO and sync sent it) is the user's too, unless it is
 * linked to someone else.
 */
final class UserProfiles
{
    /**
     * @param ProfileRepository $profiles Profile storage.
     */
    public function __construct(private ProfileRepository $profiles)
    {
    }

    /**
     * The user's profile, or null when the user never interacted.
     *
     * @throws DatabaseError
     */
    public function find(int $userId): ?ProfileRecord
    {
        $linked = $this->profiles->findByWpUserId($userId);
        if (null !== $linked) {
            return $linked;
        }
        $byAuthor = $this->profiles->findByAuthor(AuthorId::fromUserId($userId));
        if (null === $byAuthor || (null !== $byAuthor->wpUserId && $byAuthor->wpUserId !== $userId)) {
            return null;
        }

        return $byAuthor;
    }
}
