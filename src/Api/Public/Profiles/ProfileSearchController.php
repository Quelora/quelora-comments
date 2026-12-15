<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Profiles\ProfilePrivacy;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowEntry;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\KeysetPage;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * The profile lists and searches (specs/public-api.md §6): `GET /profile/{author}/search`,
 * `GET /profile/search-followers` and `GET /profile/blocked`.
 *
 * Privacy (decision D31): another member's comments, likes, shares and bookmarks answer 403 when their owner hides
 * their activity (or shows it to followers only and the caller does not follow them), and a blocked list is only
 * ever the caller's own. An unknown author answers 404 instead of 500.
 *
 * Follower lists (decision D89) are anybody's, as in the original: 25 per page, newest follow first, with the
 * caller's flags. While the administrator has following switched off their pages are empty, and the account search
 * keeps the members the caller follows.
 *
 * A list or account search query longer than QUERY_MAX characters answers 400 (decision D132).
 */
final class ProfileSearchController extends Controller
{
    /**
     * The follower search types and the side of the follows each lists.
     */
    private const FOLLOW_TYPES = ['follower' => 'followers', 'followed' => 'following'];

    /**
     * Follower list items per page (`FOLLOWER_LIMIT`).
     */
    private const FOLLOW_PAGE = 25;

    /**
     * Candidates read for the account search, and accounts returned (`BATCH_SIZE`, `TARGET_SIZE`).
     */
    private const ACCOUNT_BATCH = 50;

    private const ACCOUNT_PAGE = 20;

    /**
     * The longest list or account search query, in characters (decision D132). The original capped only the
     * follower searches (15 characters, FollowsController::SEARCH_QUERY); longer text answers 400 with this
     * route's error shape.
     */
    public const QUERY_MAX = 100;

    public const QUERY_TOO_LONG = 'Search query is too long (max 100 chars)';

    /**
     * @param UserProfiles      $viewers   The caller's existing profile.
     * @param ProfileDirectory  $directory The profile whose lists are read.
     * @param ProfileLists      $lists     The paged lists.
     * @param ActivityItems     $items     Blocked items.
     * @param BlockRepository   $blocks    The caller's blocks.
     * @param ProfileRepository $profiles  The account search.
     * @param FollowRepository  $follows   The follower lists.
     * @param FollowRelations   $relations The caller's flags, and whether following is on.
     */
    public function __construct(
        private UserProfiles $viewers,
        private ProfileDirectory $directory,
        private ProfileLists $lists,
        private ActivityItems $items,
        private BlockRepository $blocks,
        private ProfileRepository $profiles,
        private FollowRepository $follows,
        private FollowRelations $relations
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/profile/(?P<author>[^/]+)/search',
                fn (ApiRequest $request): WP_REST_Response => $this->search($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/profile/search-followers',
                fn (ApiRequest $request): WP_REST_Response => $this->accounts($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/profile/blocked',
                fn (ApiRequest $request): WP_REST_Response => $this->blockedList($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `unifiedSearch`: a page of one of a profile's lists.
     *
     * @throws DatabaseError
     */
    private function search(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $type = Input::query($request->wp, 'type') ?? '';
        $paged = in_array($type, ProfileLists::TYPES, true);
        if (!$paged && 'blocked' !== $type && !isset(self::FOLLOW_TYPES[$type])) {
            return $this->json(['status' => 'error', 'message' => 'Invalid search type'], 400);
        }
        $owner = $this->directory->byAuthor(Input::path($request->wp, 'author'));
        if (null === $owner) {
            return $this->json(['status' => 'error', 'message' => 'Profile not found'], 404);
        }
        $viewer = $this->viewers->find($user->userId);
        $query = trim(Input::query($request->wp, 'query') ?? '');
        if ('blocked' === $type) {
            return $this->json(['status' => 'ok', 'result' => $this->blockedOf($owner, $viewer), 'has_more' => false]);
        }
        if (!$paged) {
            return $this->followPage($request, $owner, $viewer, self::FOLLOW_TYPES[$type], $query);
        }
        if (self::tooLong($query)) {
            return $this->json(['status' => 'error', 'message' => self::QUERY_TOO_LONG], 400);
        }
        if (!$this->relations->seesActivity($owner, $viewer)) {
            return $this->json(['status' => 'error', 'message' => 'Activity is private'], 403);
        }
        $page = $this->lists->page($owner, $type, Input::cursor(Input::query($request->wp, 'lastId')), $query);

        return $this->json([
            'status' => 'ok',
            'result' => $this->relations->withFlags(
                ActivityItems::withOwnership($page['items'], $viewer?->author),
                $viewer
            ),
            'has_more' => $page['hasMore'],
            'last_id' => $page['lastId'],
        ]);
    }

    /**
     * `getMoreFollowers` / `getMoreFollowing`: a page of the owner's followers or of the members the owner follows,
     * whose handle or names contain the query.
     *
     * @param string $side 'followers' or 'following'.
     * @throws DatabaseError
     */
    private function followPage(
        ApiRequest $request,
        ProfileRecord $owner,
        ?ProfileRecord $viewer,
        string $side,
        string $query
    ): WP_REST_Response {
        if ('' !== $query && 1 !== preg_match(FollowsController::SEARCH_QUERY, $query)) {
            return $this->json(['status' => 'error', 'message' => FollowsController::INVALID_QUERY], 500);
        }
        if (!$this->relations->enabled()) {
            return $this->json(['status' => 'ok', 'result' => [], 'has_more' => false, 'last_id' => null]);
        }
        $rows = $this->follows->pageOf(
            $owner->id,
            $side,
            Input::cursor(Input::query($request->wp, 'lastId')),
            $query,
            KeysetPage::fetchSize(self::FOLLOW_PAGE)
        );
        $hasMore = count($rows) > self::FOLLOW_PAGE;
        $rows = array_slice($rows, 0, self::FOLLOW_PAGE);
        $last = end($rows);
        $items = array_map(
            static fn (FollowEntry $entry): array => ProfileStubs::pageRelated($entry->profile, $entry->relId),
            $rows
        );

        return $this->json([
            'status' => 'ok',
            'result' => $this->relations->withFlags($items, $viewer),
            'has_more' => $hasMore,
            'last_id' => false === $last ? null : $last->relId,
        ]);
    }

    /**
     * `searchNewFollowers`: accounts to mention or look for, the most followed first, without the members the caller
     * already follows (while following is on). Any text up to QUERY_MAX characters is a valid query (the original
     * escaped it).
     *
     * @throws DatabaseError
     */
    private function accounts(ApiRequest $request): WP_REST_Response
    {
        $viewer = $this->viewers->find($request->requireUser()->userId);
        $query = trim(Input::query($request->wp, 'query') ?? '');
        if (self::tooLong($query)) {
            return $this->json(['status' => 'error', 'message' => self::QUERY_TOO_LONG], 400);
        }
        $following = $this->relations->enabled();
        $candidates = $this->profiles->searchAccounts($viewer?->id, $query, self::ACCOUNT_BATCH, $following);
        $items = array_map(
            static fn (ProfileRecord $profile): array => ProfileStubs::account($profile),
            array_slice($candidates, 0, self::ACCOUNT_PAGE)
        );

        return $this->json([
            'status' => 'ok',
            'result' => $this->relations->withFlags($items, $viewer),
            'has_more' => count($candidates) > self::ACCOUNT_PAGE,
        ]);
    }

    /**
     * Whether a search query is longer than QUERY_MAX characters.
     */
    private static function tooLong(string $query): bool
    {
        return mb_strlen($query, 'UTF-8') > self::QUERY_MAX;
    }

    /**
     * `getBlockedList`: the caller's blocks.
     *
     * @throws DatabaseError
     */
    private function blockedList(ApiRequest $request): WP_REST_Response
    {
        $viewer = $this->viewers->find($request->requireUser()->userId);

        return $this->json([
            'success' => true,
            'result' => null === $viewer ? [] : $this->blockedOf($viewer, $viewer),
        ]);
    }

    /**
     * The owner's blocked items when the viewer may see them; otherwise none.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function blockedOf(ProfileRecord $owner, ?ProfileRecord $viewer): array
    {
        return ProfilePrivacy::showsBlocked($owner, $viewer)
            ? $this->items->blocked($this->blocks->listByBlocker($owner->id))
            : [];
    }
}
