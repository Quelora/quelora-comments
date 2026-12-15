<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

/**
 * Exponential delay before a failed job runs again: one minute after the first failure (the runner's own period,
 * so a shorter delay would not run sooner), doubling with each failure, at most one hour.
 */
final class Backoff
{
    public const BASE_MS = 60_000;

    public const MAX_MS = 3_600_000;

    /**
     * Delay after the given failed attempt (1 for the first run).
     */
    public static function delayMs(int $attempt): int
    {
        // The exponent is capped before shifting, so a large attempt count cannot overflow.
        $exponent = min(max(0, $attempt - 1), 16);

        return min(self::MAX_MS, self::BASE_MS << $exponent);
    }
}
