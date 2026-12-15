<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ProfileDirectory;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * The profile reads (specs/public-api.md §6): `GET /profile/get`, `GET /profile/{author}/get` and
 * `GET /profile/{mention}/mention`.
 *
 * Reading one's own profile creates it on the first visit and refreshes it afterwards (`ensureProfileExists`, the
 * widget's session bootstrap). Reading another member's profile creates nothing. An unknown author answers 404
 * instead of the original's 500 (decision D31); an unknown mention keeps the original's 200 without `profile`.
 *
 * These three reads are the only answers that carry members' social accounts (decision D145, plan
 * specs/social-accounts.md §6.1, §7): SocialLinksView adds them after the profile is presented and decorated.
 */
final class ProfileReadsController extends Controller
{
    /**
     * @param Actors           $actors    The caller's profile, created when missing.
     * @param UserProfiles     $viewers   The caller's existing profile.
     * @param ProfileDirectory $directory Other members' profiles.
     * @param ProfilePresenter $presenter The profile object.
     * @param SocialLinksView|null $social Members' social accounts; null leaves them out.
     */
    public function __construct(
        private Actors $actors,
        private UserProfiles $viewers,
        private ProfileDirectory $directory,
        private ProfilePresenter $presenter,
        private ?SocialLinksView $social = null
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
                '/profile/get',
                fn (ApiRequest $request): WP_REST_Response => $this->own($request->requireUser()),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/profile/(?P<author>[^/]+)/get',
                fn (ApiRequest $request): WP_REST_Response => $this->byAuthor($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/profile/(?P<mention>[^/]+)/mention',
                fn (ApiRequest $request): WP_REST_Response => $this->mention($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `getProfile` for oneself: P-FULL with suggestions and presence.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function own(AuthenticatedUser $user): WP_REST_Response
    {
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->json(['status' => 'error', 'message' => 'Internal server error.'], 500);
        }

        return $this->json(['status' => 'ok', 'profile' => $this->shown($profile, $profile, true, true)]);
    }

    /**
     * `getProfile` by author: oneself as `GET /profile/get`, anybody else as P-PUBLIC with presence.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function byAuthor(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $author = Input::path($request->wp, 'author');
        $viewer = $this->viewers->find($user->userId);
        if ($author === $user->author || $author === $viewer?->author) {
            return $this->own($user);
        }
        $profile = $this->directory->byAuthor($author);
        if (null === $profile) {
            return $this->json(['status' => 'error', 'message' => 'Profile not found.'], 404);
        }

        return $this->json(['status' => 'ok', 'profile' => $this->shown($profile, $viewer, false, true)]);
    }

    /**
     * `getMention`: the profile with this exact handle, without presence; one's own without suggestions.
     *
     * @throws DatabaseError
     */
    private function mention(ApiRequest $request): WP_REST_Response
    {
        $profile = $this->directory->byName(Input::path($request->wp, 'mention'));
        if (null === $profile) {
            return $this->json(['status' => 'ok', 'message' => 'Profile not found.']);
        }
        $viewer = $this->viewers->find($request->requireUser()->userId);

        return $this->json(['status' => 'ok', 'profile' => $this->shown($profile, $viewer, false, false)]);
    }

    /**
     * The presented profile with the viewer's social accounts.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    private function shown(ProfileRecord $profile, ?ProfileRecord $viewer, bool $suggestions, bool $presence): array
    {
        $shown = $this->presenter->present($profile, $viewer, $suggestions, $presence);

        return null === $this->social ? $shown : $this->social->decorate($shown, $profile, $viewer);
    }
}
