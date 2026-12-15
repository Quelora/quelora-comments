<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use WP_User;

/**
 * Whether a WordPress account may act through a token: it exists and, on a network, is not marked as spam
 * (specs/widget-integration.md §7.3). Checked on every request, so a deleted or banned account loses access at once
 * instead of when its token expires.
 */
final class ActiveAccounts
{
    /**
     * Whether the user exists and is not a spammer.
     */
    public function isActive(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $user = get_userdata($userId);
        if (!$user instanceof WP_User) {
            return false;
        }

        // Only networks mark users as spam; is_user_spammy() reads a column single sites do not have.
        return !is_multisite() || !is_user_spammy($user);
    }
}
