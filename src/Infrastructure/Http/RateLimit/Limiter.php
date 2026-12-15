<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Http\ErrorResponse;
use Quelora\Comments\Infrastructure\Http\RawResponse;

/**
 * One of the original's rate limiters (`rateLimiterMiddleware.js`, specs/public-api.md §2.6): a fixed number of
 * requests per window, answered with 429 and a plain-text body once exceeded.
 *
 * @immutable
 */
final class Limiter
{
    /** 600 requests per 60 s. */
    public const GLOBAL = 'global';

    /** 10 requests per 2 s. */
    public const STRICT = 'strict';

    /**
     * Window, maximum and 429 body of each limiter, as the original defined them.
     */
    private const DEFINITIONS = [
        self::GLOBAL => [60, 600, 'Too many requests. Please try again later. [Global]'],
        self::STRICT => [2, 10, 'Too many requests. Please slow down. [Strict]'],
    ];

    /**
     * @param string $name    One of the constants.
     * @param int    $window  Window length in seconds.
     * @param int    $max     Requests allowed per window.
     * @param string $message Body of the 429 answer.
     */
    private function __construct(public string $name, public int $window, public int $max, public string $message)
    {
    }

    /**
     * The limiter of that name.
     *
     * @throws InvalidArgumentException When the name is unknown (a programming error).
     */
    public static function named(string $name): self
    {
        if (!isset(self::DEFINITIONS[$name])) {
            throw new InvalidArgumentException('Unknown rate limiter.');
        }
        [$window, $max, $message] = self::DEFINITIONS[$name];

        return new self($name, $window, $max, $message);
    }

    /**
     * The longest window of any limiter, in seconds: a counted event older than this no longer counts anywhere, so
     * the rate events table keeps nothing older (decision D88).
     */
    public static function longestWindow(): int
    {
        return max(array_map(static fn (array $definition): int => $definition[0], self::DEFINITIONS));
    }

    /**
     * The 429 answer: the original's plain-text body and its standard `RateLimit-*` headers. The headers are sent
     * on this answer only, so cacheable successful answers never carry per-client values.
     *
     * @param int $retryAfter Seconds until a request may succeed again.
     */
    public function rejection(int $retryAfter): RawResponse
    {
        $retryAfter = (string) max(1, $retryAfter);

        return ErrorResponse::text(429, $this->message, [
            'RateLimit-Limit' => (string) $this->max,
            'RateLimit-Remaining' => '0',
            'RateLimit-Reset' => $retryAfter,
            'Retry-After' => $retryAfter,
        ]);
    }
}
