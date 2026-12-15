<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Follows\Follows;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowEntry;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\KeysetPage;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Settings\JsValue;
use WP_REST_Response;

/**
 * The follow routes (decision D89; specs/public-api.md §6): `POST /profile/{userId}/follow`,
 * `DELETE /profile/{userId}/follow`, `DELETE /profile/{userId}/cancel-follow`,
 * `PATCH /profile/{userId}/follow/approve` and `GET /profile/mutuals`. `userId` is the other member's author hash.
 *
 * Bodies and statuses are the original's, with these differences:
 *
 * - While the administrator has following switched off, the four writes answer 403
 *   `{"status":"error","message":"Following is turned off on this site."}` and change nothing: the widget hides the
 *   buttons then (`followers.enabled: false`), so only an old cached page can still send them. The mutuals list is
 *   empty, as every follow list.
 * - An unknown member answers 404 `{"status":"ok","message":"User not found."}` on every write (the original's 500
 *   on follow and approve came from an exception, decision D31).
 * - Following or asking to follow a member one blocked, or who blocked one, answers 403
 *   `{"status":"error","message":"You cannot follow this member."}` (the porting notes' recommendation).
 * - A suspended member cannot follow or approve (decision D27: a ban stops what others see); unfollowing,
 *   cancelling and rejecting stay possible.
 */
final class FollowsController extends Controller
{
    /**
     * The original's `validateSearchQuery` for follower searches.
     */
    public const SEARCH_QUERY = '/^[a-zA-Z0-9áéíóúÁÉÍÓÚñÑ\s]{1,15}$/uD';

    /**
     * The original's answer to a query that fails SEARCH_QUERY.
     */
    public const INVALID_QUERY = 'Invalid search query. Only letters, numbers and spaces are allowed (max 15 chars)';

    /**
     * Mutuals per page (`FOLLOWER_LIMIT`).
     */
    private const MUTUALS_PAGE = 25;

    /**
     * @param Suspensions      $suspensions The ban check of follows and approvals.
     * @param Actors           $actors      The follower's profile, created when missing.
     * @param UserProfiles     $viewers     The caller's existing profile (the other routes create none).
     * @param ProfileDirectory $directory   The other member.
     * @param Follows          $follows     The writes.
     * @param FollowRelations  $relations   Whether following is on.
     * @param FollowRepository $lists       The mutual follows.
     */
    public function __construct(
        private Suspensions $suspensions,
        private Actors $actors,
        private UserProfiles $viewers,
        private ProfileDirectory $directory,
        private Follows $follows,
        private FollowRelations $relations,
        private FollowRepository $lists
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
                '/profile/(?P<userId>[^/]+)/follow',
                fn (ApiRequest $request): WP_REST_Response => $this->follow($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'DELETE',
                '/profile/(?P<userId>[^/]+)/follow',
                fn (ApiRequest $request): WP_REST_Response => $this->unfollow($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'DELETE',
                '/profile/(?P<userId>[^/]+)/cancel-follow',
                fn (ApiRequest $request): WP_REST_Response => $this->cancel($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'PATCH',
                '/profile/(?P<userId>[^/]+)/follow/approve',
                fn (ApiRequest $request): WP_REST_Response => $this->answer($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/profile/mutuals',
                fn (ApiRequest $request): WP_REST_Response => $this->mutuals($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `followUser`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function follow(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        if (!$this->relations->enabled()) {
            return $this->switchedOff();
        }
        $memberId = Input::path($request->wp, 'userId');
        if ($memberId === $user->author) {
            return $this->json(['status' => 'ok', 'message' => 'Cannot follow yourself.'], 403);
        }
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $target = $this->directory->byAuthor($memberId);
        if (null === $target) {
            return $this->userNotFound();
        }
        $actor = $this->actors->ensure($user);
        if (null === $actor) {
            return $this->json(['status' => 'error', 'message' => 'Internal server error.'], 500);
        }

        return match ($this->follows->follow($actor, $target)) {
            // A profile whose author is not derived from the user id (imported from the cloud) is still oneself.
            Follows::SELF => $this->json(['status' => 'ok', 'message' => 'Cannot follow yourself.'], 403),
            Follows::BLOCKED => $this->json(['status' => 'error', 'message' => 'You cannot follow this member.'], 403),
            Follows::ALREADY_FOLLOWING => $this->json(['status' => 'ok', 'message' => 'Already following.']),
            Follows::ALREADY_REQUESTED => $this->json(['status' => 'ok', 'message' => 'Follow request already sent']),
            Follows::REQUESTED => $this->json([
                'status' => 'ok',
                'message' => 'Follow request sent',
                'requiresApproval' => true,
            ]),
            default => $this->json([
                'status' => 'ok',
                'message' => 'You are now following this user',
                'requiresApproval' => false,
            ]),
        };
    }

    /**
     * `unfollowUser`.
     *
     * @throws DatabaseError
     */
    private function unfollow(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        if (!$this->relations->enabled()) {
            return $this->switchedOff();
        }
        $target = $this->directory->byAuthor(Input::path($request->wp, 'userId'));
        if (null === $target) {
            return $this->userNotFound();
        }
        $actor = $this->viewers->find($user->userId);
        if (null === $actor || !$this->follows->unfollow($actor, $target)) {
            return $this->json(['status' => 'ok', 'message' => 'Not following.']);
        }

        return $this->json(['status' => 'ok', 'message' => 'Unfollowed successfully.']);
    }

    /**
     * `cancelFollowRequest`.
     *
     * @throws DatabaseError
     */
    private function cancel(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        if (!$this->relations->enabled()) {
            return $this->switchedOff();
        }
        $target = $this->directory->byAuthor(Input::path($request->wp, 'userId'));
        if (null === $target) {
            return $this->userNotFound();
        }
        $actor = $this->viewers->find($user->userId);
        if (null === $actor || !$this->follows->cancel($actor, $target)) {
            return $this->json(['status' => 'ok', 'message' => 'No pending request found.'], 404);
        }

        return $this->json(['status' => 'ok', 'message' => 'Follow request cancelled']);
    }

    /**
     * `approveFollowRequest`: `approve` truthy approves (JavaScript truthiness, as the original read it), anything
     * else rejects.
     *
     * @throws DatabaseError
     */
    private function answer(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        if (!$this->relations->enabled()) {
            return $this->switchedOff();
        }
        $approve = JsValue::truthy(Input::body($request->wp)['approve'] ?? null);
        if ($approve) {
            $suspended = $this->suspensions->refusal($user);
            if (null !== $suspended) {
                return $suspended;
            }
        }
        $requester = $this->directory->byAuthor(Input::path($request->wp, 'userId'));
        if (null === $requester) {
            return $this->userNotFound();
        }
        $owner = $this->viewers->find($user->userId);
        $answered = null === $owner ? null : $this->follows->answer($owner, $requester, $approve);
        if (null === $answered) {
            return $this->json(['status' => 'ok', 'message' => 'Request not found'], 404);
        }

        return $this->json(['status' => 'ok', 'message' => $answered ? 'Request approved' : 'Request rejected']);
    }

    /**
     * `getMutuals`: members the caller follows who follow the caller back, newest follow first.
     *
     * @throws DatabaseError
     */
    private function mutuals(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $query = trim(Input::query($request->wp, 'query') ?? '');
        if ('' !== $query && 1 !== preg_match(self::SEARCH_QUERY, $query)) {
            return $this->json(['status' => 'error', 'message' => self::INVALID_QUERY], 500);
        }
        $viewer = $this->viewers->find($user->userId);
        if (null === $viewer || !$this->relations->enabled()) {
            return $this->json(['status' => 'ok', 'result' => [], 'has_more' => false, 'last_id' => null]);
        }
        $rows = $this->lists->mutuals(
            $viewer->id,
            Input::cursor(Input::query($request->wp, 'lastId')),
            $query,
            KeysetPage::fetchSize(self::MUTUALS_PAGE)
        );
        $hasMore = count($rows) > self::MUTUALS_PAGE;
        $rows = array_slice($rows, 0, self::MUTUALS_PAGE);
        $last = end($rows);

        return $this->json([
            'status' => 'ok',
            'result' => array_map(static fn (FollowEntry $entry): array => self::mutual($entry), $rows),
            'has_more' => $hasMore,
            'last_id' => false === $last ? null : $last->relId,
        ]);
    }

    /**
     * A mutuals item: the relation id, the profile's public fields, its last activity and the flags (both follow
     * each other by definition). Presence is out of scope: never online.
     *
     * @return array<string, mixed>
     */
    private static function mutual(FollowEntry $entry): array
    {
        $profile = $entry->profile;
        $item = ['rel_id' => $entry->relId, '_id' => $profile->id];
        $item += ['author' => $profile->author, 'name' => $profile->name];
        $optional = [
            'picture' => $profile->picture,
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
            'locale' => $profile->locale,
        ];

        return $item + array_filter($optional, static fn (?string $value): bool => null !== $value)
            + [
                'lastActivityDate' => ApiDate::fromSql($profile->lastActivityDate),
                'isFollowing' => true,
                'isFollower' => true,
                'isFollowRequestSent' => false,
                'online' => false,
                'lastSeen' => null,
            ];
    }

    /**
     * Following is switched off by the administrator.
     */
    private function switchedOff(): WP_REST_Response
    {
        return $this->json(['status' => 'error', 'message' => 'Following is turned off on this site.'], 403);
    }

    /**
     * The other member is unknown.
     */
    private function userNotFound(): WP_REST_Response
    {
        return $this->json(['status' => 'ok', 'message' => 'User not found.'], 404);
    }
}
