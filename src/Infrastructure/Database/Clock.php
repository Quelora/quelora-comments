<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

/**
 * Time source for every stored date.
 *
 * Dates are written by PHP, never by `NOW()`, because the connection's time zone is not guaranteed to be UTC
 * (specs/data-model.md §1.2, DT). Injecting the clock keeps millisecond values reproducible in tests.
 */
interface Clock
{
    /**
     * Current time as Unix epoch milliseconds (UTC).
     */
    public function milliseconds(): int;
}
