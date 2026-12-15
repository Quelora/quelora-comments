<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Identity;

/**
 * The WordPress user a valid bearer token names. Capabilities are never taken from the token: callers ask WordPress
 * about this user (specs/widget-integration.md §7.3).
 *
 * @immutable
 */
final class AuthenticatedUser
{
    /**
     * @param int    $userId WordPress user id (`uid` claim).
     * @param string $author `sha256((string) $userId)`, 64 lowercase hex (`author` claim).
     */
    public function __construct(public int $userId, public string $author)
    {
    }
}
