<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Cache\ObjectCache;

/**
 * Counters in the persistent object cache, as IpRateLimiter keeps them.
 */
final class ObjectCacheCounters implements CounterStore
{
    /**
     * @param ObjectCache $cache A persistent object cache.
     */
    public function __construct(private ObjectCache $cache)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function increment(string $key, int $ttl): int
    {
        return $this->cache->increment($key, $ttl);
    }
}
