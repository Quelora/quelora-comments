<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * A profile in the admin projection of the users list (specs/admin-api.md U1 `ProfileRow`), which the ban routes
 * answer too (M5, M6): the original returned the whole document there, password hash and push keys included (Defect
 * D8).
 *
 * Optional fields the profile does not have are left out, as Mongo's projection did. `location` and `geohash` are
 * null (geolocation is out of scope) and `pushSubscriptions` is empty (push is out of scope); the `_id` of the
 * `privacy` and `session` sub-documents is not stored.
 */
final class ProfileRow
{
    /**
     * @return array<string, mixed>
     */
    public static function of(ProfileRecord $profile): array
    {
        $settings = $profile->settings;
        $optional = [
            'given_name' => $profile->givenName,
            'family_name' => $profile->familyName,
            'email' => $profile->email,
            'picture' => $profile->picture,
            'locale' => $profile->locale,
        ];

        return [
            '_id' => $profile->id,
            'cid' => AdminCid::LOCAL,
            'author' => $profile->author,
            'name' => $profile->name,
        ] + array_filter($optional, static fn (?string $value): bool => null !== $value) + [
            'bookmarksCount' => $profile->bookmarksCount,
            'commentsCount' => $profile->commentsCount,
            'followersCount' => $profile->followersCount,
            'followingCount' => $profile->followingCount,
            'likesCount' => $profile->likesCount,
            'sharesCount' => $profile->sharesCount,
            'isBanned' => $profile->isBanned,
            'settings' => [
                'notifications' => [
                    'web' => $settings->notificationsWeb,
                    'email' => $settings->notificationsEmail,
                    'push' => $settings->notificationsPush,
                    'newFollowers' => $settings->notificationsNewFollowers,
                    'postLikes' => $settings->notificationsPostLikes,
                    'comments' => $settings->notificationsComments,
                    'newPost' => $settings->notificationsNewPost,
                ],
                'interface' => [
                    'defaultLanguage' => $settings->interfaceDefaultLanguage,
                    'defaultTheme' => $settings->interfaceDefaultTheme,
                ],
                'privacy' => [
                    'followerApproval' => $settings->privacyFollowerApproval,
                    'showActivity' => $settings->privacyShowActivity,
                ],
                'session' => [
                    'rememberSession' => $settings->sessionRememberSession,
                ],
            ],
            'location' => null,
            'geohash' => null,
            'pushSubscriptions' => [],
            'lastActivityViewed' => ApiDate::fromSql($profile->lastActivityViewed),
            'created_at' => ApiDate::fromSql($profile->createdAt),
            'updated_at' => ApiDate::fromSql($profile->updatedAt),
        ];
    }
}
