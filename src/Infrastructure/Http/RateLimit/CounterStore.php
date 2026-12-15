<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * Counters that outlive the request without the database: a persistent object cache (ObjectCacheCounters) or APCu
 * (ApcuCounters).
 */
interface CounterStore
{
    /**
     * Adds one to a counter and returns the new count, starting a missing counter at 1 with the given lifetime.
     *
     * @param int $ttl Seconds until a newly created counter expires.
     */
    public function increment(string $key, int $ttl): int;
}
