<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

use RuntimeException;

/**
 * Raised when a bearer token is refused. The message names the reason only: neither the token nor any of its claims
 * is part of it, so the exception can be logged without leaking a credential.
 */
final class InvalidToken extends RuntimeException
{
    /**
     * Not three base64url parts of JSON objects, or longer than any token the plugin issues.
     */
    public static function malformed(): self
    {
        return new self('The token is malformed.');
    }

    /**
     * The header names another algorithm than HS256 (`none` and RS256 included).
     */
    public static function unsupportedAlgorithm(): self
    {
        return new self('The token is not signed with HS256.');
    }

    /**
     * The signature does not match: the token was changed, or signed with another secret.
     */
    public static function badSignature(): self
    {
        return new self('The token signature does not match.');
    }

    /**
     * A required claim is missing or has the wrong type.
     */
    public static function missingClaim(string $claim): self
    {
        return new self(sprintf('The token has no valid "%s" claim.', $claim));
    }

    /**
     * `exp` has passed.
     */
    public static function expired(): self
    {
        return new self('The token has expired.');
    }

    /**
     * `nbf` or `iat` lies in the future.
     */
    public static function notYetValid(): self
    {
        return new self('The token is not valid yet.');
    }

    /**
     * `iss` or `aud` is not this site's API.
     */
    public static function otherSite(): self
    {
        return new self('The token was issued for another site.');
    }

    /**
     * `author` is not the author of the user `uid` names.
     */
    public static function userMismatch(): self
    {
        return new self('The token names two different users.');
    }

    /**
     * The user the token names does not exist any more, or is marked as spam or deleted.
     */
    public static function inactiveUser(): self
    {
        return new self('The token names no active user.');
    }
}
