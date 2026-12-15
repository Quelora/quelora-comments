<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The member a personal data request is about: the WordPress account and its Quelora profile.
 */
final class Member
{
    /**
     * @param int           $userId  The account's id.
     * @param ProfileRecord $profile Its profile.
     */
    public function __construct(public int $userId, public ProfileRecord $profile)
    {
    }
}
