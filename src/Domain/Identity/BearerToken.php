<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * Reads the token of an `Authorization: Bearer <token>` header as the original `authMiddleware` did: the header must
 * start with `Bearer ` (case-sensitive), and the token is the text up to the next space.
 */
final class BearerToken
{
    private const PREFIX = 'Bearer ';

    /**
     * Whether the header has the bearer form at all (the original's "missing or malformed" check).
     */
    public static function present(?string $header): bool
    {
        return null !== $header && str_starts_with($header, self::PREFIX);
    }

    /**
     * The token of a bearer header, or null when there is none to verify: no bearer header, an empty token, or the
     * strings `null` and `undefined` a script writes when its variable is unset (the original treated them as no
     * token too).
     */
    public static function fromHeader(?string $header): ?string
    {
        if (!self::present($header)) {
            return null;
        }
        $token = trim(explode(' ', substr((string) $header, strlen(self::PREFIX)), 2)[0]);

        return in_array($token, ['', 'null', 'undefined'], true) ? null : $token;
    }
}
