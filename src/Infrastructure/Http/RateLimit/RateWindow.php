<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

/**
 * One limiter's current window for one actor: the key of a row of the rate events table (decision D88).
 *
 * Windows are fixed, as the object cache counters' are (IpRateLimiter): they start at a multiple of the limiter's
 * length. The bucket is a hash of the limiter's name and the actor, so the table holds no address or user id in
 * clear and every bucket has the same length.
 *
 * @immutable
 */
final class RateWindow
{
    /**
     * @param string $bucket SHA-256 of the limiter's name and the actor, 64 hexadecimal characters.
     * @param int    $start  Start of the window, in epoch seconds.
     */
    public function __construct(public string $bucket, public int $start)
    {
    }

    /**
     * The window of the limiter that holds the instant.
     *
     * @param string $actor Who is counted: `author:` and the member's author id, or `ip:` and the client address.
     * @param int    $now   The instant, in epoch milliseconds.
     */
    public static function current(Limiter $limiter, string $actor, int $now): self
    {
        $windowMs = $limiter->window * 1000;

        return new self(
            hash('sha256', $limiter->name . "\n" . $actor),
            intdiv($now, $windowMs) * $limiter->window
        );
    }
}
