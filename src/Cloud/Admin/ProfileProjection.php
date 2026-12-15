<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Admin;

use stdClass;

/**
 * The profile the admin app may see (specs/cloud-mode.md §3.5): the fields of specs/admin-api.md U1, copied from the
 * cloud's profile, the rest left behind. The cloud's U1 adds push subscriptions and the location; its M5 and M6 return
 * the whole document, password hash and push keys included (admin-api §6 D8). The profile is rebuilt from this list,
 * never by deleting known fields, so fields the cloud adds later never reach the browser.
 *
 * As in local mode, `pushSubscriptions` is always `[]` (push is not offered, and an empty list hides the push button)
 * and `location` and `geohash` are null.
 */
final class ProfileProjection
{
    /** Fields copied as they are, in the order of the local projection (ProfileRow). */
    private const FIELDS = [
        '_id',
        'cid',
        'author',
        'name',
        'given_name',
        'family_name',
        'email',
        'picture',
        'locale',
        'bookmarksCount',
        'commentsCount',
        'followersCount',
        'followingCount',
        'likesCount',
        'sharesCount',
        'isBanned',
    ];

    /** The `settings` sub-keys of the local projection. */
    private const SETTINGS = [
        'notifications' => ['web', 'email', 'push', 'newFollowers', 'postLikes', 'comments', 'newPost'],
        'interface' => ['defaultLanguage', 'defaultTheme'],
        'privacy' => ['followerApproval', 'showActivity'],
        'session' => ['rememberSession'],
    ];

    /** Fields copied after the settings. */
    private const DATES = ['lastActivityViewed', 'created_at', 'updated_at'];

    /**
     * The projection of one cloud profile; an empty object for anything that is not a profile.
     *
     * @return array<string, mixed>|stdClass
     */
    public static function of(mixed $profile): array|stdClass
    {
        if (!is_array($profile) || [] === $profile) {
            return new stdClass();
        }
        $row = self::copy($profile, self::FIELDS);
        if (is_array($profile['settings'] ?? null)) {
            $settings = [];
            foreach (self::SETTINGS as $group => $keys) {
                if (is_array($profile['settings'][$group] ?? null)) {
                    $settings[$group] = (object) self::copy($profile['settings'][$group], $keys);
                }
            }
            $row['settings'] = (object) $settings;
        }
        $row += ['location' => null, 'geohash' => null, 'pushSubscriptions' => []];

        return $row + self::copy($profile, self::DATES);
    }

    /**
     * The listed fields of a document that it has, scalars and null only (no field of the projection holds an
     * object; one that does in the cloud is left behind).
     *
     * @param array<mixed> $document
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private static function copy(array $document, array $fields): array
    {
        $copy = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $document) && (null === $document[$field] || is_scalar($document[$field]))) {
                $copy[$field] = $document[$field];
            }
        }

        return $copy;
    }
}
