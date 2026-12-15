<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use WP_REST_Response;

/**
 * Why a route that requires a user refused the request, as the response the widget expects: the original's
 * `{"message": "..."}` body (specs/public-api.md §2.4, §2.7).
 *
 * A 401 makes the widget drop its token and, with widget change W3, ask the page for a new one (decision D4).
 *
 * @immutable
 */
final class AuthenticationFailure
{
    /**
     * The original `authMiddleware` message for a request without a bearer header.
     */
    public const MISSING = 'Authorization token missing or malformed.';

    /**
     * The original's (then unreachable) message for a token that does not verify; the plugin sends it (D4).
     */
    public const INVALID = 'Invalid or expired token.';

    /**
     * Sent when the server cannot check tokens at all (no OpenSSL, malformed encryption key). Not a 401: the token
     * may be valid, and a 401 would log the user out for a server fault.
     */
    public const UNAVAILABLE = 'Internal Server Error';

    private function __construct(public int $status, public string $message)
    {
    }

    /**
     * No bearer header.
     */
    public static function missing(): self
    {
        return new self(401, self::MISSING);
    }

    /**
     * A bearer token that does not verify.
     */
    public static function invalid(): self
    {
        return new self(401, self::INVALID);
    }

    /**
     * Tokens cannot be verified on this server.
     */
    public static function unavailable(): self
    {
        return new self(500, self::UNAVAILABLE);
    }

    /**
     * The REST response for this failure.
     */
    public function response(): WP_REST_Response
    {
        return new WP_REST_Response(['message' => $this->message], $this->status);
    }
}
