<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use RuntimeException;
use Throwable;

/**
 * Replaces a member's avatar or background with an uploaded image (`uploadProfileMedia`, decision D32): the new file
 * is stored, the profile points to it, then the file it replaces is deleted. If the profile cannot be updated, the
 * new file is deleted instead, so no write leaves an orphan behind.
 *
 * The stored URL is under the site's uploads URL, which is what keeps `ensureProfileExists` from replacing the
 * member's choice with the WordPress avatar (PicturePolicy).
 */
final class ProfileMedia
{
    /**
     * @param ProfileRepository $profiles Profile storage.
     * @param ImageStore        $images   The uploaded files.
     * @param CacheService      $cache    Versions to bump.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private ImageStore $images,
        private CacheService $cache
    ) {
    }

    /**
     * Stores the file as the profile's `picture` or `background` and returns the profile as stored afterwards.
     *
     * @param array<string, mixed> $file  One entry of `$_FILES`, accepted by ImageStore::refusal().
     * @param string               $field `picture` or `background`.
     * @throws RuntimeException When the file cannot be stored.
     * @throws RowNotFound      When the profile disappeared meanwhile.
     * @throws DatabaseError
     */
    public function replace(ProfileRecord $profile, string $field, array $file): ProfileRecord
    {
        $url = $this->images->store($file, $field, $profile->author);
        try {
            $updated = $this->profiles->replaceImage($profile->id, $field, $url)
                ? $this->profiles->findById($profile->id)
                : null;
            if (null === $updated) {
                throw new RowNotFound('Profile not found');
            }
        } catch (Throwable $failure) {
            $this->images->delete($url, $field);
            throw $failure;
        }
        $replaced = 'picture' === $field ? $profile->picture : $profile->background;
        if ($replaced !== $url) {
            $this->images->delete($replaced, $field);
        }
        $this->cache->bump(CacheService::profile($profile->id));
        $this->cache->bump(CacheService::blocks());

        return $updated;
    }
}
