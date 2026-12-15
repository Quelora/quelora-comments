<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * A freshly signed user token and what the front end needs to store and renew it.
 *
 * @immutable
 */
final class IssuedToken
{
    /**
     * @param string $token     The compact JWT. A credential: it goes to the user's browser in a no-store response
     *                          and nowhere else (no HTML, no log).
     * @param int    $expiresAt `exp` in epoch milliseconds, the unit of the widget's `ql_sso_token_expires`.
     * @param string $author    The user's `author`, returned as `sub` by the mint endpoint.
     * @param int    $expiresIn The lifetime in seconds (`exp` - `iat`).
     */
    public function __construct(
        public string $token,
        public int $expiresAt,
        public string $author,
        public int $expiresIn = TokenIssuer::TTL_SECONDS
    ) {
    }

    /**
     * Debug output hides the token, so a dump in a log cannot leak it.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'token' => '********',
            'expiresAt' => $this->expiresAt,
            'expiresIn' => $this->expiresIn,
            'author' => $this->author,
        ];
    }
}
