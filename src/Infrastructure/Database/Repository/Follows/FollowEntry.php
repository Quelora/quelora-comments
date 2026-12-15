<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Follows;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * A profile of a follower list with the row that put it there: the follow relation for the followers, following
 * and mutual lists (its `_id` is the `rel_id` cursor), the request for the pending requests.
 *
 * @immutable
 */
final class FollowEntry
{
    /**
     * @param string        $relId     `_id` of the relation or request row.
     * @param string        $createdAt `created_at` of that row, `datetime(3)`, UTC.
     * @param ProfileRecord $profile   The other member.
     */
    public function __construct(public string $relId, public string $createdAt, public ProfileRecord $profile)
    {
    }
}
