<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications;

/**
 * The `@name` mentions of a comment text. A name is a profile handle, `^[a-zA-Z0-9]{3,15}$`
 * (specs/public-api.md §6, "What a profile is"), not glued to a letter or digit on either side, so an e-mail
 * address mentions nobody.
 */
final class Mentions
{
    /**
     * Mentions read from one text at most: a bound on the lookups a single comment can cause.
     */
    public const MAX = 10;

    private const PATTERN = '/(?<![A-Za-z0-9@])@([A-Za-z0-9]{3,15})(?![A-Za-z0-9])/';

    /**
     * The distinct names mentioned, in order of first appearance, at most MAX.
     *
     * @return list<string>
     */
    public static function names(string $text): array
    {
        if (false === preg_match_all(self::PATTERN, $text, $matches)) {
            return [];
        }

        return array_slice(array_values(array_unique($matches[1])), 0, self::MAX);
    }
}
