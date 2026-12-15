<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * Counters of the requests that create no row of their own but can cost an outbound call, for sites without a
 * persistent object cache (decision D88, amending D70): a small table, never an option.
 */
interface RateEvents
{
    /**
     * The events counted in each window.
     *
     * @param list<RateWindow> $windows
     * @return list<int> One count per window, in the same order; 0 for a window without events.
     */
    public function counts(array $windows): array;

    /**
     * Counts one event in each window, in one statement.
     *
     * @param list<RateWindow> $windows
     */
    public function add(array $windows): void;
}
