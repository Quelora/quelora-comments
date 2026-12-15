<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Id;

use InvalidArgumentException;

/**
 * Derives the `author` of a WordPress user (specs/identifiers.md, "User author").
 *
 * Used only when the plugin creates a profile: an existing profile keeps its stored `author`, which may be the
 * cloud's `sha256(email)` for profiles imported from the cloud, until its member's personal data is erased.
 */
final class AuthorId
{
    public static function fromUserId(int $userId): string
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('A user id is a positive integer.');
        }

        return hash('sha256', (string) $userId);
    }

    /**
     * The `author` a profile takes when its member's personal data is erased: `sha256("erased:{_id}")`.
     *
     * The hash of an account id can be recomputed from the id, so an erased profile cannot keep it. The replacement
     * is derived from the profile's own `_id`, which says nothing about the person, so every page of an erasure and
     * any later run agree on it. It cannot collide with the other derivations: a user id is digits only, an e-mail
     * address has an `@`, and the guests' placeholder is the hash of `guest`.
     */
    public static function erased(string $profileId): string
    {
        return hash('sha256', 'erased:' . $profileId);
    }
}
