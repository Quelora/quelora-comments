<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Frontend;

use Closure;
use Quelora\Comments\Domain\Identity\LoginDiscriminator;

/**
 * The logged-in hint cookie `quelora_li` (specs/widget-integration.md §7.2).
 *
 * WordPress's own logged-in cookie is HttpOnly, so the page script cannot see it. Without a readable hint, the
 * loader would have to ask the mint endpoint on every page view of every anonymous visitor to learn there is no
 * session. The hint grants nothing: the endpoint still authenticates from WordPress's cookies.
 *
 * Its value is the login's discriminator (LoginDiscriminator, decision D143): opaque, no personal data, different for
 * every login. The loader keeps the token it minted together with the discriminator and reuses the token on later
 * page views only while the hint still carries the same value, so a logout followed by another login, of the same
 * or another user, always mints a new token.
 *
 * It is set with the logged-in cookie, with the same lifetime, and cleared with it. As a safety net, a front-end page
 * rendered for a logged-in user whose hint is missing or does not match the login (a login that predates the plugin
 * or this value, a cookie removed by the browser) sets it again: such pages are personal, so page caches do not store
 * them. A hint left behind by a session that ended elsewhere costs one refused mint request, after which the loader
 * drops it.
 */
final class LoginHint
{
    /**
     * Cookie name.
     */
    public const COOKIE = 'quelora_li';

    /** @var Closure(string, string, array<string, mixed>): void */
    private Closure $setCookie;

    /**
     * @param (Closure(string, string, array<string, mixed>): void)|null $setCookie Sends a cookie (name, value,
     *                                                                             setcookie() options);
     *                                                                             setcookie() by default.
     */
    public function __construct(?Closure $setCookie = null)
    {
        $this->setCookie = $setCookie ?? static function (string $name, string $value, array $options): void {
            if (!headers_sent()) {
                setcookie($name, $value, $options);
            }
        };
    }

    /**
     * The cookie path: that of WordPress's logged-in cookie.
     */
    public static function path(): string
    {
        return defined('COOKIEPATH') && is_string(COOKIEPATH) && '' !== COOKIEPATH ? COOKIEPATH : '/';
    }

    /**
     * The cookie domain: that of WordPress's cookies, '' for the current host.
     */
    public static function domain(): string
    {
        // WordPress defines it as false unless wp-config.php sets a domain.
        $domain = defined('COOKIE_DOMAIN') ? constant('COOKIE_DOMAIN') : false;

        return is_string($domain) ? $domain : '';
    }

    /**
     * `set_logged_in_cookie`: WordPress is sending the logged-in cookie; the hint gets the discriminator of its
     * session token and the same expiry (0 for a session cookie, when "Remember me" was not checked).
     *
     * @param mixed $cookie     The logged-in cookie value; its session token is read when `$token` is not given.
     * @param mixed $expire     When the cookie expires, as a Unix time, or 0.
     * @param mixed $expiration When the login expires (unused).
     * @param mixed $userId     The user (unused).
     * @param mixed $scheme     `logged_in` (unused).
     * @param mixed $token      The login's session token.
     */
    public function onLoggedInCookie(
        mixed $cookie = null,
        mixed $expire = 0,
        mixed $expiration = null,
        mixed $userId = null,
        mixed $scheme = null,
        mixed $token = null
    ): void {
        if (!is_string($token) || '' === $token) {
            $parsed = is_string($cookie) ? wp_parse_auth_cookie($cookie, 'logged_in') : false;
            $token = is_array($parsed) ? $parsed['token'] : '';
        }
        $value = LoginDiscriminator::forSessionToken($token);
        $this->send('' === $value ? '1' : $value, is_numeric($expire) ? (int) $expire : 0);
    }

    /**
     * `clear_auth_cookie`: WordPress is clearing the auth cookies (logout, session ended).
     */
    public function onClearAuthCookie(): void
    {
        // The same past time WordPress uses for its own cookies.
        $this->send('', time() - YEAR_IN_SECONDS);
    }

    /**
     * `template_redirect` and the mint request (`wp_ajax_quelora_refresh_token`): restores a missing hint, or replaces
     * one that does not match the login (a hint of an earlier version was `1`), for a logged-in user. A page's own
     * scripts already see the new value, and the loader reads it again after the mint.
     */
    public function onFrontEndRequest(): void
    {
        if (!is_user_logged_in()) {
            return;
        }
        $value = LoginDiscriminator::current();
        if ('' === $value) {
            $value = '1';
        }
        $current = isset($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : null;
        if ($current !== $value) {
            $this->send($value, 0);
        }
    }

    /**
     * Sends the cookie. It is readable by scripts (that is its purpose), `SameSite=Lax`, and `Secure` when
     * WordPress's logged-in cookie is.
     */
    private function send(string $value, int $expires): void
    {
        ($this->setCookie)(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => self::path(),
            'domain' => self::domain(),
            'secure' => self::secure(),
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * WordPress's rule for its logged-in cookie: secure when the request is HTTPS and the site address is HTTPS too,
     * so a site that serves its pages over HTTP still sends the hint with them.
     */
    private static function secure(): bool
    {
        return is_ssl() && 'https' === wp_parse_url((string) get_option('home'), PHP_URL_SCHEME);
    }
}
