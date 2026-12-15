<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Infrastructure\Database\Clock;

/**
 * Rate limits writes without a persistent object cache: a write is refused when the user already created as many
 * rows within a limiter's window as the limiter allows requests (decision D70). Windows slide, as rows carry
 * their own time; writes that create no row (an unlike, a delete) are not counted, except on the routes whose
 * requests can cost an outbound call: there the user's counted events of each window are added (decision D88).
 */
final class WriteRateLimiter
{
    /**
     * @param WriteHistory $history The user's recent rows.
     * @param Clock        $clock   Decides the windows.
     */
    public function __construct(private WriteHistory $history, private Clock $clock)
    {
    }

    /**
     * The first limiter, in route order, that the user exceeded, or null when the write may proceed.
     *
     * @param list<Limiter>    $limiters
     * @param list<RateWindow> $events   The user's current event windows, one per limiter in the same order; empty
     *                                   when the route counts no events.
     */
    public function exceeded(array $limiters, string $author, array $events = []): ?Limiter
    {
        if ([] === $limiters) {
            return null;
        }
        $now = $this->clock->milliseconds();
        $since = array_map(static fn (Limiter $limiter): int => $now - $limiter->window * 1000, $limiters);
        $counts = $this->history->countSince($author, $since, $events);
        foreach ($limiters as $index => $limiter) {
            if (($counts[$index] ?? 0) >= $limiter->max) {
                return $limiter;
            }
        }

        return null;
    }
}
