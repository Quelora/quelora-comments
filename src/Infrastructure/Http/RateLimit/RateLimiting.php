<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\RateLimit;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * Applies a route's rate limiters the way decisions D70 and D88 allow on the site at hand.
 *
 * - With a persistent object cache: every request is counted per client address before authentication, with the
 *   original's windows, statuses and bodies.
 * - Without one: reads are not limited, and writes by a user are limited after authentication from the rows the
 *   user already wrote. Routes whose requests can cost an outbound call without creating a row of their own
 *   (Route::$rateEvents) also count those requests in the rate events table, per member or, for anonymous
 *   requests, per client address, against the same limits. No request ever writes an option or a transient to
 *   count.
 */
final class RateLimiting
{
    /**
     * @param ObjectCache      $cache  Decides the mode (persistent or not).
     * @param IpRateLimiter    $ips    Counters in the object cache.
     * @param WriteRateLimiter $writes Counts from stored rows.
     * @param EventRateLimiter $events Counters in the rate events table.
     */
    public function __construct(
        private ObjectCache $cache,
        private IpRateLimiter $ips,
        private WriteRateLimiter $writes,
        private EventRateLimiter $events
    ) {
    }

    /**
     * The 429 answer of the first exceeded limiter, before authentication (persistent cache only).
     */
    public function beforeAuthentication(Route $route, string $ip): ?WP_REST_Response
    {
        if (!$this->cache->isPersistent()) {
            return null;
        }
        foreach ($route->limiters as $name) {
            $limiter = Limiter::named($name);
            $retryAfter = $this->ips->hit($limiter, $ip);
            if (null !== $retryAfter) {
                return $limiter->rejection($retryAfter);
            }
        }

        return null;
    }

    /**
     * The 429 answer after authentication (no persistent cache only): for a user's write, from the rows the user
     * wrote and, on routes that count events, the user's events; for any other request to such a route, from the
     * events of the user or of the address. Other anonymous requests and reads have nothing to count.
     */
    public function afterAuthentication(Route $route, ?AuthenticatedUser $user, string $ip): ?WP_REST_Response
    {
        if ($this->cache->isPersistent() || [] === $route->limiters) {
            return null;
        }
        $rows = $route->isWrite() && null !== $user;
        if (!$rows && !$route->rateEvents) {
            return null;
        }
        $limiters = array_map([Limiter::class, 'named'], $route->limiters);
        $actor = self::actor($user, $ip);
        if (null !== $user && $rows) {
            $windows = $route->rateEvents ? $this->events->windows($limiters, $actor) : [];
            $exceeded = $this->writes->exceeded($limiters, $user->author, $windows);
        } else {
            $exceeded = $this->events->exceeded($limiters, $actor);
        }

        return null === $exceeded ? null : $exceeded->rejection($exceeded->window);
    }

    /**
     * Counts an admitted request of a route that counts events, once it has its answer (no persistent cache only).
     * An answer of 201 created the request's own row, which the write limiter counts already; any other answer
     * created none, and may have cost the site a provider call (a refused comment, an edit, a translation, a GIF
     * search).
     */
    public function record(Route $route, ?AuthenticatedUser $user, string $ip, WP_REST_Response $answer): void
    {
        if (!$route->rateEvents || [] === $route->limiters || 201 === $answer->get_status()) {
            return;
        }
        if ($this->cache->isPersistent()) {
            return;
        }
        $this->events->record(array_map([Limiter::class, 'named'], $route->limiters), self::actor($user, $ip));
    }

    /**
     * Who a request is counted for: the member, whatever address they use, or the address of an anonymous request.
     * A member is named by their public author id, which exists before their first profile row does.
     */
    private static function actor(?AuthenticatedUser $user, string $ip): string
    {
        return null === $user ? 'ip:' . $ip : 'author:' . $user->author;
    }
}
