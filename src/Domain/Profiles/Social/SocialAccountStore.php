<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles\Social;

use WP_User;

/**
 * Where members' social accounts are kept (plan specs/social-accounts.md §4): a per-site user option of the member's
 * WordPress account, `quelora_social_links` (on multisite each site keeps its own). WordPress deletes it with the
 * account. Nothing else in the plugin reads user options, which keeps the accounts out of every list by construction.
 */
final class SocialAccountStore
{
    /** The user option's name (WordPress adds the site's table prefix). */
    public const OPTION = 'quelora_social_links';

    /**
     * The member's accounts; empty for a user without any, or that no longer exists.
     */
    public function read(int $userId): SocialAccounts
    {
        if ($userId <= 0) {
            return new SocialAccounts();
        }

        return SocialAccounts::fromStored(get_user_option(self::OPTION, $userId));
    }

    /**
     * Stores the member's accounts; deletes the option when none is left.
     */
    public function save(int $userId, SocialAccounts $accounts): void
    {
        if ($userId <= 0) {
            return;
        }
        if ($accounts->isEmpty() && SocialAccounts::DEFAULT_AUDIENCE === $accounts->whatsappAudience) {
            delete_user_option($userId, self::OPTION);

            return;
        }
        update_user_option($userId, self::OPTION, $accounts->toStored(gmdate('Y-m-d\TH:i:s\Z')));
    }

    /**
     * Removes every account and WhatsApp's audience (a moderator's clear, the privacy eraser).
     *
     * @return bool Whether something was stored.
     */
    public function clear(int $userId): bool
    {
        if ($userId <= 0 || false === get_user_option(self::OPTION, $userId)) {
            return false;
        }
        delete_user_option($userId, self::OPTION);

        return true;
    }

    /**
     * The account's "Website" (`user_url`), which prefills the form; `''` when there is none.
     */
    public function accountWebsite(int $userId): string
    {
        $user = $userId > 0 ? get_userdata($userId) : false;

        return $user instanceof WP_User ? trim((string) $user->user_url) : '';
    }
}
