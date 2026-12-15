<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * A moderator banning a member or lifting the ban (the original's `updateBanStatus`, specs/admin-api.md M5, M6).
 *
 * A ban only sets the flag the public routes check before every write (decision D27, `Suspensions`): a banned member
 * creates, replies, edits, likes and reports nothing and cannot change their public profile, while what they wrote
 * stays until a moderator hides it. The member's cached profile reads are invalidated (decision D70), in place of the
 * original's `deleteProfileCache`.
 */
final class MemberBans
{
    /**
     * @param ProfileRepository $profiles Profiles.
     * @param CacheService      $cache    Versions to bump.
     */
    public function __construct(private ProfileRepository $profiles, private CacheService $cache)
    {
    }

    /**
     * Bans the member and returns the stored profile.
     *
     * @throws RowNotFound When the profile disappeared meanwhile.
     * @throws DatabaseError
     */
    public function ban(ProfileRecord $profile): ProfileRecord
    {
        return $this->set($profile, true);
    }

    /**
     * Lifts the ban and returns the stored profile.
     *
     * @throws RowNotFound When the profile disappeared meanwhile.
     * @throws DatabaseError
     */
    public function unban(ProfileRecord $profile): ProfileRecord
    {
        return $this->set($profile, false);
    }

    /**
     * @throws RowNotFound
     * @throws DatabaseError
     */
    private function set(ProfileRecord $profile, bool $banned): ProfileRecord
    {
        $exists = $this->profiles->setBanned($profile->id, $banned);
        $stored = $exists ? $this->profiles->findById($profile->id) : null;
        if (null === $stored) {
            throw new RowNotFound('Profile not found');
        }
        $this->cache->bump(CacheService::profile($profile->id));
        $this->cache->bump(CacheService::blocks());

        return $stored;
    }
}
