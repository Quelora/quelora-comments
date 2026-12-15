<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\ErrorResponse;
use WP_REST_Response;

/**
 * The ban check of the comment writes (decision D27, specs/services.md §19): a banned profile creates, replies,
 * edits, likes and reports nothing. It runs first, so a banned writer costs no moderation call, and it creates no
 * profile: a user who never interacted cannot be banned. Deleting one's own comment stays allowed.
 */
final class Suspensions
{
    /**
     * @param UserProfiles $profiles The writer's existing profile.
     */
    public function __construct(private UserProfiles $profiles)
    {
    }

    /**
     * The 403 answer for a banned writer, or null when the user may write.
     *
     * @throws DatabaseError
     */
    public function refusal(AuthenticatedUser $user): ?WP_REST_Response
    {
        $profile = $this->profiles->find($user->userId);

        return null !== $profile && $profile->isBanned
            ? ErrorResponse::message(403, 'Your account has been suspended.')
            : null;
    }
}
