<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use InvalidArgumentException;
use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ProfileEdits;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * The member's own changes (specs/public-api.md §6): `PATCH /profile/settings` (one setting) and
 * `PATCH /profile/update-fields` (handle and names). Both answer the updated P-FULL with suggestions.
 *
 * Settings keep the original's single 500 for every invalid input. A banned member cannot change their public
 * fields (decision D27); their own settings (notifications, privacy, language) stay theirs to change, since they
 * show nothing to others.
 */
final class ProfileSettingsController extends Controller
{
    /**
     * @param Suspensions       $suspensions The ban check.
     * @param Actors            $actors      The caller's profile, created when missing.
     * @param ProfileRepository $profiles    Settings storage.
     * @param ProfileEdits      $edits       The fields edit.
     * @param ProfilePresenter  $presenter   The profile object.
     * @param CacheService      $cache       Versions to bump.
     */
    public function __construct(
        private Suspensions $suspensions,
        private Actors $actors,
        private ProfileRepository $profiles,
        private ProfileEdits $edits,
        private ProfilePresenter $presenter,
        private CacheService $cache
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'PATCH',
                '/profile/settings',
                fn (ApiRequest $request): WP_REST_Response => $this->settings($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'PATCH',
                '/profile/update-fields',
                fn (ApiRequest $request): WP_REST_Response => $this->fields($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `updateProfileSettings`: `{key, value}`, keys and coercion as SettingsChange resolves them.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function settings(ApiRequest $request): WP_REST_Response
    {
        $failed = $this->json(['status' => 'error', 'message' => 'Internal Server Error.'], 500);
        $body = Input::body($request->wp);
        $key = $body['key'] ?? null;
        // `value` may be null, but must be sent; a key that is not text failed the original's `key.replace()`.
        if (!is_string($key) || '' === $key || !array_key_exists('value', $body)) {
            return $failed;
        }
        $profile = $this->actors->ensure($request->requireUser());
        if (null === $profile) {
            return $failed;
        }
        try {
            $updated = $this->profiles->updateSettings($profile->author, $key, $body['value']);
        } catch (InvalidArgumentException | RowNotFound | DatabaseError) {
            // Every failure of the original's update, validators and database included, was this one 500.
            return $failed;
        }
        $this->cache->bump(CacheService::profile($updated->id));
        // `privacy.showActivity` decides who the blocks list (task 11.2).
        $this->cache->bump(CacheService::blocks());

        return $this->json(['status' => 'ok', 'profile' => $this->presenter->present($updated, $updated, true, false)]);
    }

    /**
     * `updateProfileFields`: business refusals answer 200 with `success: false`, as in the original.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function fields(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->json(['success' => false, 'message' => 'Profile not found.']);
        }
        $edit = $this->edits->resolve($profile, Input::body($request->wp));
        if (null !== $edit->refusal) {
            return $this->json(['success' => false, 'message' => $edit->refusal], $edit->status);
        }
        if (!$edit->changed) {
            return $this->json(['success' => true, 'message' => 'No changes detected.']);
        }
        $updated = $this->edits->apply($profile, $edit);
        if (null === $updated) {
            // Another member took the handle between the check and the write.
            return $this->json(['success' => false, 'message' => 'Username is already taken.']);
        }

        return $this->json([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'profile' => $this->presenter->present($updated, $updated, true, false),
        ]);
    }
}
