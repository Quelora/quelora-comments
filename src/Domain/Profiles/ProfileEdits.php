<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Closure;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * Stores a member's edit of their handle and names (`updateProfileFields`, specs/data-model.md §4.4).
 *
 * The names are mirrored to the WordPress account's first and last name: the account is where they come from
 * (ProfileSync copies them on every account update), so an edit made in the widget would otherwise be undone by the
 * next change to the account in wp-admin. Renaming does not rewrite `@mentions` in existing comments, as in the
 * original.
 */
final class ProfileEdits
{
    /** @var Closure(string): string */
    private Closure $sanitize;

    /**
     * @param ProfileRepository       $profiles Profile storage.
     * @param WordPressUsers          $users    The accounts the names are mirrored to.
     * @param CacheService            $cache    Versions to bump.
     * @param Closure(string): string $sanitize Cleans a submitted name (`sanitize_text_field`).
     */
    public function __construct(
        private ProfileRepository $profiles,
        private WordPressUsers $users,
        private CacheService $cache,
        Closure $sanitize
    ) {
        $this->sanitize = $sanitize;
    }

    /**
     * Resolves the request body against the stored profile (see ProfileEdit).
     *
     * @param array<string, mixed> $body The JSON body's fields.
     * @throws DatabaseError
     */
    public function resolve(ProfileRecord $profile, array $body): ProfileEdit
    {
        return ProfileEdit::resolve(
            $profile,
            $body,
            fn (string $name): bool => null !== $this->profiles->findByName($name),
            $this->sanitize
        );
    }

    /**
     * Stores an accepted, changed edit; returns the profile as stored afterwards, or null when another member took
     * the handle between the check and the write.
     *
     * @throws RowNotFound   When the profile disappeared meanwhile.
     * @throws DatabaseError
     */
    public function apply(ProfileRecord $profile, ProfileEdit $edit): ?ProfileRecord
    {
        try {
            $exists = $this->profiles->updateFields($profile->id, $edit->name, $edit->givenName, $edit->familyName);
        } catch (DuplicateRow $duplicate) {
            if ('name' === $duplicate->key()) {
                return null;
            }
            throw $duplicate;
        }
        $updated = $exists ? $this->profiles->findById($profile->id) : null;
        if (null === $updated) {
            throw new RowNotFound('Profile not found');
        }
        if (null !== $profile->wpUserId) {
            $this->users->updateNames($profile->wpUserId, $edit->givenName, $edit->familyName);
        }
        $this->cache->bump(CacheService::profile($profile->id));
        $this->cache->bump(CacheService::blocks());

        return $updated;
    }
}
