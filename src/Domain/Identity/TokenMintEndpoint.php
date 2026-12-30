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
 * `action=quelora_refresh_token`, the original plugin's action name, for logged-in users.
 *
 * Every request carries a WordPress nonce, checked before anything else is read or done: a request without a valid
 * one is refused, so another site cannot make a member's browser ask for a token (or, in cloud mode, queue their
 * profile sync). The nonce is not printed in the page, whose HTML a page cache may serve to someone else: the loader
 * asks WordPress for it first, at core's own `admin-ajax.php?action=rest-nonce`, which answers logged-in users only
 * and whose answer another origin cannot read. POST answers are never stored by page caches, and the response forbids
 * storing it anywhere.
 *
 * The endpoint is the same in both modes; the token's key follows the mode (TokenIssuer). After each token it hands
 * the user to an optional listener, which in cloud mode queues the user's first profile sync (specs/cloud-mode.md
 * §5.2) without calling the cloud.
 */
final class TokenMintEndpoint
{
    /**
     * The admin-ajax action.
     */
    public const ACTION = 'quelora_refresh_token';

    /**
     * The nonce's action: the one core's `rest-nonce` gives to a logged-in user.
     */
    public const NONCE_ACTION = 'wp_rest';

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
     * `wp_ajax_quelora_refresh_token`: checks the nonce, answers and ends the request.
     */
    public function handle(): void
    {
        if (false === check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            $this->send(MintResponse::refused(403));

            return;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))
            : 'GET';

        $this->send($this->respond($method));
    }

    /**
     * Sends an answer and ends the request.
     */
    private function send(MintResponse $response): void
    {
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
     * The answer for the current WordPress user, to a request whose nonce handle() verified.
     *
     * @param string $method HTTP method.
     */
    public function respond(string $method): MintResponse
    {
        if ('POST' !== strtoupper($method)) {
            // A GET answer could be stored by a cache along the way.
            return MintResponse::refused(405);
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
}
