<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export\Documents;

use Quelora\Comments\Cloud\Export\ExtendedJson as Json;

/**
 * The derived `profilefollowings` collection, the mirror of each `quelora_profile_followers` row
 * (specs/data-model.md §9.2, D89): `{profile_id: P, follower_id: F}` becomes `{profile_id: F, following_id: P}` with
 * the row's `_id` and `created_at`.
 */
final class ProfileFollowingMapper implements DocumentMapper
{
    /**
     * {@inheritDoc}
     */
    public function document(array $row, array $children): array
    {
        return [
            '_id' => Json::oid(Row::text($row, '_id')),
            'profile_id' => Json::oid(Row::text($row, 'follower_id')),
            'following_id' => Json::oid(Row::text($row, 'profile_id')),
            'created_at' => Json::date(Row::text($row, 'created_at')),
        ];
    }
}
