<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Events;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * A member a domain event names, with what a listener needs to decide whether the event counts for them without
 * reading the profile again: the ban flag and the WordPress account link (specs/gamification.md §4.1, §4.2).
 *
 * @immutable
 */
final class EventMember
{
    /**
     * @param string   $profileId The profile `_id`.
     * @param bool     $banned    Whether the member is banned (`isBanned`) when the event happened.
     * @param int|null $wpUserId  The WordPress account the profile belongs to; null for a guest of an import or an
     *                            erased account.
     */
    public function __construct(
        public string $profileId,
        public bool $banned,
        public ?int $wpUserId
    ) {
    }

    /**
     * The member of a profile row.
     */
    public static function of(ProfileRecord $profile): self
    {
        return new self($profile->id, $profile->isBanned, $profile->wpUserId);
    }
}
