<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * Counts requests per client address in a persistent object cache, in fixed windows like the original's
 * `express-rate-limit` memory store. Every request counts, the rejected ones too, as there.
 *
 * Only RateLimiting calls it, and only when the cache is persistent: nothing here may fall back to options or
 * transients (decision D70).
 */
final class IpRateLimiter
{
    /**
     * @param ObjectCache $cache A persistent object cache.
     * @param Clock       $clock Decides the window.
     */
    public function __construct(private ObjectCache $cache, private Clock $clock)
    {
    }

    /**
     * Counts one request; returns null while the limiter allows it, otherwise the seconds until its window ends.
     */
    public function hit(Limiter $limiter, string $ip): ?int
    {
        $windowMs = $limiter->window * 1000;
        $now = $this->clock->milliseconds();
        $window = intdiv($now, $windowMs);
        // Hashed: an IPv6 address may contain characters some backends refuse in keys, and keys are not data.
        $key = sprintf('rl:%s:%s:%d', $limiter->name, md5($ip), $window);
        $count = $this->cache->increment($key, $limiter->window);
        if ($count <= $limiter->max) {
            return null;
        }

        return (int) ceil((($window + 1) * $windowMs - $now) / 1000);
    }
}
