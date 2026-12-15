<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

/**
 * The real clock: the system time, truncated to milliseconds like JavaScript's `Date.now()`.
 */
final class SystemClock implements Clock
{
    /**
     * {@inheritDoc}
     */
    public function milliseconds(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
