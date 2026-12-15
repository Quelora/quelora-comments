<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * What a member's privacy settings let another member see (decision D31). The original stored
 * `settings.privacy.showActivity` but never enforced it, and returned anybody's blocked list (specs/public-api.md
 * §6, open questions "Privacy check is dead code").
 *
 * - The owner sees everything of their own profile.
 * - Others see the activity lists (comments, likes, shares) and the bookmarks when the owner shows activity to
 *   `everyone`, or to `followers` and they follow the owner (decision D89; while the administrator has following
 *   switched off nobody follows anybody, so `followers` then hides them like `onlyme`). `onlyme` hides them from
 *   everybody else.
 * - Nobody but the owner sees whom the owner blocked.
 */
final class ProfilePrivacy
{
    /**
     * The `showActivity` value that shows the activity to followers only.
     */
    public const FOLLOWERS = 'followers';

    /**
     * Whether the viewer is the profile's owner.
     */
    public static function isOwner(ProfileRecord $profile, ?ProfileRecord $viewer): bool
    {
        return null !== $viewer && $viewer->id === $profile->id;
    }

    /**
     * Whether the viewer may see the profile's comments, likes, shares and bookmarks.
     *
     * @param bool $viewerFollows Whether the viewer follows the owner (false while following is switched off).
     */
    public static function showsActivity(
        ProfileRecord $profile,
        ?ProfileRecord $viewer,
        bool $viewerFollows = false
    ): bool {
        if (self::isOwner($profile, $viewer)) {
            return true;
        }

        return match ($profile->settings->privacyShowActivity) {
            'everyone' => true,
            self::FOLLOWERS => $viewerFollows,
            default => false,
        };
    }

    /**
     * Whether the viewer may see the profiles the owner blocked.
     */
    public static function showsBlocked(ProfileRecord $profile, ?ProfileRecord $viewer): bool
    {
        return self::isOwner($profile, $viewer);
    }
}
