<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Repository\Comments;

/**
 * The orders of a thread, a replies list and a nested tree (`getSortCriteria`, specs/public-api.md §4.1 step 5).
 * Every order ends with `_id` as the tie-breaker.
 */
final class ThreadSort
{
    /** Hot score, computed at query time (decisions D26, D90), then `_id`, both descending. The default. */
    public const SMART = 'smart';

    /** `created_at` then `_id`, descending. */
    public const NEWEST = 'newest';

    /** `created_at` then `_id`, ascending. */
    public const OLDEST = 'oldest';

    /** `likesCount` then `_id`, descending. */
    public const TOP = 'top';

    private const ALL = [self::SMART, self::NEWEST, self::OLDEST, self::TOP];

    /**
     * The order a `sort` query value asks for: unknown or missing values are `smart`, as in the original.
     */
    public static function fromQuery(?string $value): string
    {
        return in_array($value, self::ALL, true) ? (string) $value : self::SMART;
    }

    /**
     * Whether the order compares a score (hot score or likes) rather than the creation order, so its cursor needs
     * the cursor comment's own value.
     */
    public static function byScore(string $sort): bool
    {
        return self::SMART === $sort || self::TOP === $sort;
    }
}
