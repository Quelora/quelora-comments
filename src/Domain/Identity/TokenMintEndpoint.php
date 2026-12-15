<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Closure;
use JsonException;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Domain\Profiles\WordPressUsers;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;

/**
 * The cache-safe mint endpoint (specs/widget-integration.md §7.2, decision D3): `POST admin-ajax.php` with
 * `action=quelora_refresh_token`, the original plugin's action name, registered for logged-in and anonymous visitors.
 *
 * admin-ajax rather than a REST route: REST cookie authentication requires a nonce, and a nonce cannot live in HTML a
 * page cache may serve to someone else. Cross-site requests are refused from the `Origin` and `Sec-Fetch-Site`
 * headers instead; a `nonce` parameter, which the original plugin's script sent, is still verified when present.
 * Even a forged request would gain nothing: the browser does not let another origin read the response. POST answers
 * are never stored by page caches, and the response forbids storing it anywhere.
 *
 * The endpoint is the same in both modes; the token's key follows the mode (TokenIssuer). After each token it hands
 * the user to an optional listener, which in cloud mode queues the user's first profile sync (specs/cloud-mode.md
 * §5.2) without calling the cloud.
 */
final class TokenMintEndpoint
{
    /**
     * The admin-ajax action, and the nonce action of the original plugin.
     */
    public const ACTION = 'quelora_refresh_token';

    /**
     * Sent with every answer: the body is a credential of one user.
     */
    public const CACHE_CONTROL = 'no-store, private';

    /** @var (Closure(UserIdentity): void)|null */
    private ?Closure $minted;

    /**
     * @param TokenIssuer                        $issuer   Signs the token.
     * @param WordPressUsers                     $users    The claims of the current user.
     * @param ActiveAccounts                     $accounts Refuses spam accounts.
     * @param (Closure(UserIdentity): void)|null $minted   Called with the user after each token issued.
     */
    public function __construct(
        private TokenIssuer $issuer,
        private WordPressUsers $users,
        private ActiveAccounts $accounts,
        ?Closure $minted = null
    ) {
        $this->minted = $minted;
    }

    /**
     * `wp_ajax_quelora_refresh_token` and `wp_ajax_nopriv_quelora_refresh_token`: answers and ends the request.
     */
    public function handle(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is optional by design (see above).
        $response = $this->respond(
            self::server('REQUEST_METHOD') ?? 'GET',
            self::server('HTTP_ORIGIN'),
            self::server('HTTP_SEC_FETCH_SITE'),
            isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : null
        );
        // phpcs:enable

        nocache_headers();
        if (!headers_sent()) {
            // Replaces the longer value of nocache_headers() with the one the spec names.
            header('Cache-Control: ' . self::CACHE_CONTROL);
        }
        // LiteSpeed Cache caches some responses on its own; this is its documented opt-out.
        do_action('litespeed_control_set_nocache', 'quelora session');
        wp_send_json($response->body, $response->status);
    }

    /**
     * The answer for a request, for the current WordPress user.
     *
     * @param string      $method    HTTP method.
     * @param string|null $origin    `Origin` header, when sent.
     * @param string|null $fetchSite `Sec-Fetch-Site` header, when sent.
     * @param string|null $nonce     `nonce` parameter, when sent.
     */
    public function respond(string $method, ?string $origin, ?string $fetchSite, ?string $nonce): MintResponse
    {
        if ('POST' !== strtoupper($method)) {
            // A GET answer could be stored by a cache along the way.
            return MintResponse::refused(405);
        }
        if (
            (null !== $origin && !self::isSiteOrigin($origin))
            || (null !== $fetchSite && 'same-origin' !== $fetchSite)
            || (null !== $nonce && false === wp_verify_nonce($nonce, self::ACTION))
        ) {
            return MintResponse::refused(403);
        }

        $userId = get_current_user_id();
        $identity = $this->accounts->isActive($userId) ? $this->users->identity($userId) : null;
        if (null === $identity) {
            return MintResponse::refused(401);
        }

        try {
            $token = $this->issuer->issue($identity);
        } catch (CryptoUnavailable | InvalidEncryptionKey | JsonException | TokenKeyUnavailable) {
            return MintResponse::refused(500);
        }
        if (null !== $this->minted) {
            ($this->minted)($identity);
        }

        return MintResponse::issued($token, self::logoutUrl(), LoginDiscriminator::current());
    }

    /**
     * Where the widget sends the user to log out: WordPress's logout URL, back to the page that asked for the token.
     * Unescaped, because it is JSON for a script, not HTML (wp_logout_url() returns it HTML-escaped).
     */
    private static function logoutUrl(): string
    {
        $referer = wp_get_referer();

        return wp_specialchars_decode(wp_logout_url(false === $referer ? home_url('/') : $referer), ENT_QUOTES);
    }

    /**
     * Whether an `Origin` header names the site itself: the origin of the home or site URL, port included, or one
     * WordPress allows (`allowed_http_origins`).
     *
     * WordPress's own list drops the port (`get_allowed_http_origins()`), so on a site served on a port other than
     * the scheme's default, such as `http://localhost:8889`, it refuses the site's own pages.
     */
    private static function isSiteOrigin(string $origin): bool
    {
        if ('' !== is_allowed_http_origin($origin)) {
            return true;
        }

        return in_array($origin, [self::originOf(home_url()), self::originOf(site_url())], true);
    }

    /**
     * The origin of a URL as a browser sends it (`scheme://host[:port]`, the port only when not the scheme's
     * default), or '' when the URL has no scheme or host.
     */
    private static function originOf(string $url): string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $default = 'https' === $scheme ? 443 : 80;

        return $scheme . '://' . strtolower($parts['host']) . (null === $port || $default === $port ? '' : ':' . $port);
    }

    /**
     * A request header or server value, when present.
     */
    private static function server(string $name): ?string
    {
        return isset($_SERVER[$name]) ? sanitize_text_field(wp_unslash($_SERVER[$name])) : null;
    }
}
