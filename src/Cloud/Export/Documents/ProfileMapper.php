<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * `quelora_profiles` → `profiles` (specs/data-model.md §4.1, §15.1). Not exported: `wp_user_id` (local only),
 * `password` and `vaultPepper` (out of scope, no default), the `_id` of the `settings.privacy` and
 * `settings.session` sub-documents (Mongoose adds them when the cloud saves the profile). The out-of-scope fields
 * with a default get it: `pushSubscriptions: []`, `location: null`, `geohash: null`, `geoHistory: []`.
 */
final class ProfileMapper implements DocumentMapper
{
    private const COUNTERS = [
        'bookmarksCount',
        'commentsCount',
        'followersCount',
        'followingCount',
        'blockedCount',
        'likesCount',
        'sharesCount',
    ];

    private const NOTIFICATIONS = ['web', 'email', 'push', 'newFollowers', 'postLikes', 'comments', 'newPost'];

    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        $document = [
            '_id' => Json::oid(Row::text($row, '_id')),
            'author' => Row::text($row, 'author'),
            'name' => Row::text($row, 'name'),
        ];
        foreach (['given_name', 'family_name', 'email', 'picture', 'background', 'locale'] as $field) {
            Row::unlessNull($document, $field, Row::nullable($row, $field));
        }
        foreach (self::COUNTERS as $field) {
            $document[$field] = Json::number(Row::text($row, $field));
        }
        foreach (['isBanned', 'isDeleted', 'isVerified'] as $field) {
            $document[$field] = Json::bool(Row::text($row, $field));
        }
        $document['lastActivityDate'] = Json::date(Row::text($row, 'lastActivityDate'));
        $document['trust'] = [
            'score' => Json::number(Row::text($row, 'trust_score')),
            'level' => Json::number(Row::text($row, 'trust_level')),
            'last_calc' => Json::date(Row::text($row, 'trust_last_calc')),
        ];
        $document['pushSubscriptions'] = [];
        $notifications = [];
        foreach (self::NOTIFICATIONS as $key) {
            $notifications[$key] = Json::bool(Row::text($row, 'settings_notifications_' . $key));
        }
        $document['settings'] = [
            'notifications' => $notifications,
            'privacy' => [
                'followerApproval' => Json::bool(Row::text($row, 'settings_privacy_followerApproval')),
                'showActivity' => Row::text($row, 'settings_privacy_showActivity'),
            ],
            'interface' => [
                'defaultLanguage' => Row::text($row, 'settings_interface_defaultLanguage'),
                'defaultTheme' => Row::text($row, 'settings_interface_defaultTheme'),
            ],
            'session' => [
                'rememberSession' => Json::bool(Row::text($row, 'settings_session_rememberSession')),
            ],
        ];
        $document['location'] = null;
        $document['geohash'] = null;
        $document['geoHistory'] = [];
        $document['lastActivityViewed'] = Json::date(Row::text($row, 'lastActivityViewed'));
        $document['created_at'] = Json::date(Row::text($row, 'created_at'));
        $document['updated_at'] = Json::date(Row::text($row, 'updated_at'));

        return $document;
    }
}
