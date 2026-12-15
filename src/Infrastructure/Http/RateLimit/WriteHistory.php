<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * The rows a user already wrote, which stand in for rate-limit counters on sites without a persistent object
 * cache (decision D70): counting them costs one read and no write. On routes whose requests may create no row but
 * cost an outbound call, the user's counted events (decision D88) are added in the same reads.
 */
interface WriteHistory
{
    /**
     * How many rows the user created since each instant, plus the events counted in the window of the same index.
     *
     * @param string           $author The user's `author` hash.
     * @param list<int>        $since  Instants in epoch milliseconds.
     * @param list<RateWindow> $events The user's current windows in the rate events table, one per instant in the
     *                                 same order; empty on routes that count no events.
     * @return list<int> One count per instant, in the same order.
     */
    public function countSince(string $author, array $since, array $events = []): array;
}
