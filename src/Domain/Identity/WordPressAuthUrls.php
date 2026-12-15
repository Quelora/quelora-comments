<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * The WordPress screens that replace the widget's own login, logout, registration and password change (decision D1:
 * the widget runs in external-session mode). The URLs carry no nonce and no user data, so they can go into the remote
 * config that every visitor shares and caches (specs/widget-integration.md §5.2).
 */
final class WordPressAuthUrls
{
    /**
     * The login screen, without `redirect_to`: the widget appends the current page itself.
     */
    public function login(): string
    {
        return wp_login_url();
    }

    /**
     * The logout screen without a nonce. WordPress asks the visitor to confirm there; the page script hands the
     * widget a nonce-bearing logout URL with the session token (widget change W4), which then replaces this one.
     */
    public function logout(): string
    {
        return add_query_arg('action', 'logout', wp_login_url());
    }

    /**
     * The registration screen, or null when the site does not let visitors register.
     */
    public function registration(): ?string
    {
        return get_option('users_can_register') ? wp_registration_url() : null;
    }

    /**
     * The WordPress profile screen, where members change their password: the widget's profile form links there
     * instead of offering its own password change (decision D89, `login.profileUrl`). It is the same URL for every
     * visitor, unlike get_edit_profile_url(), which depends on the current user on a network.
     */
    public function profile(): string
    {
        return admin_url('profile.php');
    }
}
