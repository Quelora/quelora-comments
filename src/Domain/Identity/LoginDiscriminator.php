<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * An opaque value that tells one WordPress login from another (specs/widget-integration.md §7.2, decision D143).
 *
 * It is a keyed hash of the login's session token (`wp_get_session_token()`, the token WordPress stores in the
 * logged-in cookie and in the user's session list), so it changes with every login, every user switch and every
 * logout, and stays the same for the whole of one login. It carries no personal data: without the site's salt it
 * reveals neither the session token nor the user, and the session token cannot be derived from it.
 *
 * The hint cookie carries it and the mint endpoint returns it, so the loader reuses a session token only within the
 * login that minted it.
 */
final class LoginDiscriminator
{
    /**
     * Hex characters kept (128 bits).
     */
    private const LENGTH = 32;

    /**
     * The value for a session token, or '' without one.
     */
    public static function forSessionToken(string $sessionToken): string
    {
        if ('' === $sessionToken) {
            return '';
        }

        return substr(hash_hmac('sha256', 'quelora_li|' . $sessionToken, wp_salt('logged_in')), 0, self::LENGTH);
    }

    /**
     * The value for the current request's login (its logged-in cookie), or '' without one.
     */
    public static function current(): string
    {
        return self::forSessionToken(wp_get_session_token());
    }
}
