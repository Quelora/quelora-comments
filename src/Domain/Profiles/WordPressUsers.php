<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Profiles;

use WP_User;

/**
 * Reads a profile's identity from a WordPress account, with the values the original plugin's SSO token and user
 * sync carried: `user_email`, the `first_name` and `last_name` meta, `get_avatar_url()` and the site locale
 * (quelora-wp-plugin, class-quelora-sso.php and class-quelora-sync.php).
 *
 * The avatar follows the site's "Show Avatars" setting, as WordPress's own `get_avatar()` does: a site that turned
 * avatars off gets no picture, so the widget does not load the avatar service's images (Gravatar by default) for
 * every visitor of the thread.
 */
final class WordPressUsers
{
    /**
     * The identity of an existing user, or null when there is no such user.
     */
    public function identity(int $userId): ?UserIdentity
    {
        if ($userId <= 0) {
            return null;
        }
        $user = get_userdata($userId);
        if (!$user instanceof WP_User) {
            return null;
        }
        $avatar = get_option('show_avatars') ? get_avatar_url($userId) : false;

        return new UserIdentity(
            $userId,
            $user->user_email,
            (string) get_user_meta($userId, 'first_name', true),
            (string) get_user_meta($userId, 'last_name', true),
            is_string($avatar) && '' !== $avatar ? $avatar : null,
            // The original token sent the site locale, not the user's admin language.
            get_locale()
        );
    }

    /**
     * The account's locale: its profile's "Language" setting, else the site's (`get_user_locale()`, the locales the
     * notification e-mails fall back to). Null when WordPress names none.
     */
    public function locale(int $userId): ?string
    {
        $locale = get_user_locale($userId);

        return '' === $locale ? null : $locale;
    }

    /**
     * Whether the user still exists (on multisite, deleting a user from one site only removes the membership).
     */
    public function exists(int $userId): bool
    {
        return $userId > 0 && get_userdata($userId) instanceof WP_User;
    }

    /**
     * Copies names edited in the widget to the account's first and last name (a removed name becomes empty, as
     * WordPress stores it). Nothing happens for a user that no longer exists.
     */
    public function updateNames(int $userId, ?string $givenName, ?string $familyName): void
    {
        if (!$this->exists($userId)) {
            return;
        }
        update_user_meta($userId, 'first_name', $givenName ?? '');
        update_user_meta($userId, 'last_name', $familyName ?? '');
    }

    /**
     * The uploads base URL, which marks avatars uploaded through the plugin (PicturePolicy).
     */
    public function uploadsBaseUrl(): string
    {
        $uploads = wp_get_upload_dir();

        return (string) $uploads['baseurl'];
    }
}
