<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Api\Public\Comments\Suspensions;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Profiles\ImageStore;
use Quelora\Comments\Domain\Profiles\ProfileMedia;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Route;
use RuntimeException;
use WP_REST_Response;

/**
 * `POST /profile/update-media` (specs/public-api.md §6): a `multipart/form-data` upload of the avatar (`picture`)
 * or the cover (`background`); the first file part decides, as with the original's `upload.any()`.
 *
 * Stricter than the original (decision D32): the file must be a JPEG, PNG or WebP image (anything else answers 400
 * `Invalid image file.`), and the file it replaces is deleted. A file over 5 MB keeps the original's 500
 * `File too large`. A banned member cannot change their images (decision D27).
 */
final class ProfileMediaController extends Controller
{
    /**
     * The profile fields a file part may be named after.
     */
    private const FIELDS = ['picture', 'background'];

    /**
     * @param Suspensions      $suspensions The ban check.
     * @param Actors           $actors      The caller's profile, created when missing.
     * @param ImageStore       $images      The file checks.
     * @param ProfileMedia     $media       Stores the file on the profile.
     * @param ProfilePresenter $presenter   The profile object.
     */
    public function __construct(
        private Suspensions $suspensions,
        private Actors $actors,
        private ImageStore $images,
        private ProfileMedia $media,
        private ProfilePresenter $presenter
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
                '/profile/update-media',
                fn (ApiRequest $request): WP_REST_Response => $this->upload($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `uploadProfileMedia`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function upload(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $files = $request->wp->get_file_params();
        $field = array_key_first($files);
        if (null === $field) {
            return $this->json(['status' => 'error', 'message' => 'No image file provided.'], 400);
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->json(['status' => 'ok', 'message' => 'Profile not found.'], 404);
        }
        $file = self::entry($files[$field]);
        if (!in_array($field, self::FIELDS, true) || null === $file) {
            return $this->json(['status' => 'error', 'message' => 'Invalid field name.'], 400);
        }
        $refusal = $this->images->refusal($file);
        if (ImageStore::TOO_LARGE === $refusal) {
            // The original's upload limit failed in its global error handler.
            return $this->failure('File too large');
        }
        if (null !== $refusal) {
            return $this->json(['status' => 'error', 'message' => 'Invalid image file.'], 400);
        }
        try {
            $updated = $this->media->replace($profile, $field, $file);
        } catch (RuntimeException) {
            // Storage, database or a profile deleted meanwhile: the original's catch-all answer.
            return $this->json(['status' => 'error', 'message' => 'Internal Server Error.'], 500);
        }

        return $this->json([
            'status' => 'ok',
            'message' => 'Image uploaded successfully.',
            'profile' => $this->presenter->present($updated, $updated, false, false),
        ]);
    }

    /**
     * One `$_FILES` entry with text keys, or null when the part is not a single file.
     *
     * @return array<string, mixed>|null
     */
    private static function entry(mixed $file): ?array
    {
        if (!is_array($file)) {
            return null;
        }
        $entry = [];
        foreach ($file as $key => $value) {
            $entry[(string) $key] = $value;
        }

        return $entry;
    }
}
