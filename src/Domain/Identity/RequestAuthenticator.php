<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use WP_REST_Request;

/**
 * Authenticates public API requests from their bearer token only, never from WordPress cookies: the widget calls
 * from a Web Worker without a REST nonce, so WordPress treats those requests as anonymous anyway, and the token is
 * the credential (specs/widget-integration.md §7.3). Permission callbacks must not use is_user_logged_in().
 *
 * Decision D4: routes with optional auth treat a missing, invalid or expired token as anonymous and never answer 401;
 * routes with required auth answer 401 for both a missing and an invalid token.
 */
final class RequestAuthenticator
{
    /**
     * @param TokenVerifier $verifier Checks the token.
     */
    public function __construct(private TokenVerifier $verifier)
    {
    }

    /**
     * The user of a route that requires one, or the failure to answer with.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function required(WP_REST_Request $request): AuthenticatedUser|AuthenticationFailure
    {
        $header = self::authorizationHeader($request);
        if (!BearerToken::present($header)) {
            return AuthenticationFailure::missing();
        }
        $token = BearerToken::fromHeader($header);
        if (null === $token) {
            return AuthenticationFailure::invalid();
        }
        try {
            return $this->verifier->verify($token);
        } catch (InvalidToken) {
            return AuthenticationFailure::invalid();
        } catch (CryptoUnavailable | InvalidEncryptionKey) {
            return AuthenticationFailure::unavailable();
        }
    }

    /**
     * The user of a route where authentication is optional, or null for an anonymous request.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function optional(WP_REST_Request $request): ?AuthenticatedUser
    {
        $token = BearerToken::fromHeader(self::authorizationHeader($request));
        if (null === $token) {
            return null;
        }
        try {
            return $this->verifier->verify($token);
        } catch (InvalidToken | CryptoUnavailable | InvalidEncryptionKey) {
            return null;
        }
    }

    /**
     * The `Authorization` header. WordPress fills the request from `HTTP_AUTHORIZATION` or, behind some rewrite
     * setups, `REDIRECT_HTTP_AUTHORIZATION`; Apache with mod_php may hide it from both and expose it only through
     * getallheaders().
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private static function authorizationHeader(WP_REST_Request $request): ?string
    {
        $header = $request->get_header('authorization');
        if (null !== $header || !function_exists('getallheaders')) {
            return $header;
        }
        foreach (getallheaders() as $name => $value) {
            if (is_string($name) && 0 === strcasecmp($name, 'authorization') && is_string($value)) {
                return $value;
            }
        }

        return null;
    }
}
