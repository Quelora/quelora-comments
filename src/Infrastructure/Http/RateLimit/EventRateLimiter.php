<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * Rate limits, without a persistent object cache, the requests that create no row of their own but can make the
 * site pay for an outbound call (decision D88): each such request is counted in the rate events table, in the fixed
 * windows of the route's limiters, and a request is refused once a window holds as many as its limiter allows.
 */
final class EventRateLimiter
{
    /**
     * @param RateEvents $events The counters.
     * @param Clock      $clock  Decides the windows.
     */
    public function __construct(private RateEvents $events, private Clock $clock)
    {
    }

    /**
     * The actor's current window of each limiter, in the same order.
     *
     * @param list<Limiter> $limiters
     * @return list<RateWindow>
     */
    public function windows(array $limiters, string $actor): array
    {
        $now = $this->clock->milliseconds();

        return array_map(
            static fn (Limiter $limiter): RateWindow => RateWindow::current($limiter, $actor, $now),
            $limiters
        );
    }

    /**
     * The first limiter, in route order, whose window already holds as many of the actor's events as it allows, or
     * null when the request may proceed. Reads nothing for a route without limiters.
     *
     * @param list<Limiter> $limiters
     */
    public function exceeded(array $limiters, string $actor): ?Limiter
    {
        if ([] === $limiters) {
            return null;
        }
        $counts = $this->events->counts($this->windows($limiters, $actor));
        foreach ($limiters as $index => $limiter) {
            if (($counts[$index] ?? 0) >= $limiter->max) {
                return $limiter;
            }
        }

        return null;
    }

    /**
     * Counts one event of the actor in each limiter's current window.
     *
     * @param list<Limiter> $limiters
     */
    public function record(array $limiters, string $actor): void
    {
        if ([] !== $limiters) {
            $this->events->add($this->windows($limiters, $actor));
        }
    }
}
