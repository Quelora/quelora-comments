<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions;

/**
 * Adds fields to the profile objects of a response, after the caches (specs/gamification.md §8.4, §11.1 item 6):
 * the comment objects of `/thread`, `/replies` and `/nested` and of a new or edited comment, and the profile of the
 * profile routes. The thread body stays cached for every reader; the decorator runs on each response, so what it
 * adds is as fresh as its own data (and its own cache).
 *
 * Called once per response with every distinct profile of it, so one query can serve the whole page.
 */
interface ProfileDecorator
{
    /**
     * The fields to set on the profile objects of these profiles, by profile id. A field replaces the core's value
     * of the same name (`avatarFrameUrl`, `avatarFrameType`, `levelName`, `levelOrder` are `null` in the core) or is
     * added; a profile left out keeps its object as it is.
     *
     * @param list<string> $profileIds Distinct profile `_id`s, at least one.
     * @return array<string, array<string, mixed>>
     */
    public function decorate(array $profileIds): array;
}
