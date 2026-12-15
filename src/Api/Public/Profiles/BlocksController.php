<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\MemberBlocks;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `POST /profile/{userId}/block` and `DELETE /profile/{userId}/cancel-block` (specs/public-api.md §6); `userId` is
 * the other member's author hash, echoed back as `memberId`.
 *
 * Blocking oneself is refused (decision D31; the original allowed it). Blocks protect the member who makes them, so
 * a ban does not stop them (decision D27 covers writes others see).
 */
final class BlocksController extends Controller
{
    /**
     * @param Actors           $actors    The blocker's profile, created when missing.
     * @param UserProfiles     $viewers   The caller's existing profile (unblocking creates none).
     * @param ProfileDirectory $directory The other member.
     * @param MemberBlocks     $blocks    The block itself.
     */
    public function __construct(
        private Actors $actors,
        private UserProfiles $viewers,
        private ProfileDirectory $directory,
        private MemberBlocks $blocks
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'POST',
                '/profile/(?P<userId>[^/]+)/block',
                fn (ApiRequest $request): WP_REST_Response => $this->block($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'DELETE',
                '/profile/(?P<userId>[^/]+)/cancel-block',
                fn (ApiRequest $request): WP_REST_Response => $this->unblock($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `blockMember`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function block(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $memberId = Input::path($request->wp, 'userId');
        if ($memberId === $user->author) {
            return $this->json(['success' => false, 'message' => 'Cannot block yourself.'], 400);
        }
        $blocker = $this->actors->ensure($user);
        $blocked = $this->directory->byAuthor($memberId);
        if (null === $blocker || null === $blocked) {
            return $this->notFound();
        }
        // A profile whose author is not derived from the user id (imported from the cloud) is still oneself.
        if ($blocked->id === $blocker->id) {
            return $this->json(['success' => false, 'message' => 'Cannot block yourself.'], 400);
        }
        if (!$this->blocks->block($blocker, $blocked)) {
            return $this->json(['success' => false, 'message' => 'User already blocked'], 400);
        }

        return $this->json([
            'success' => true,
            'message' => 'User blocked successfully',
            'block' => true,
            'memberId' => $memberId,
        ]);
    }

    /**
     * `unBlockMember`.
     *
     * @throws DatabaseError
     */
    private function unblock(ApiRequest $request): WP_REST_Response
    {
        $memberId = Input::path($request->wp, 'userId');
        $blocker = $this->viewers->find($request->requireUser()->userId);
        $blocked = $this->directory->byAuthor($memberId);
        if (null === $blocker || null === $blocked) {
            return $this->notFound();
        }
        if (!$this->blocks->unblock($blocker, $blocked)) {
            return $this->json(['success' => false, 'message' => 'User not blocked'], 400);
        }

        return $this->json([
            'success' => true,
            'message' => 'User unblocked successfully',
            'block' => false,
            'memberId' => $memberId,
        ]);
    }

    /**
     * Either profile is unknown.
     */
    private function notFound(): WP_REST_Response
    {
        return $this->json(['success' => false, 'message' => 'Profile not found'], 404);
    }
}
