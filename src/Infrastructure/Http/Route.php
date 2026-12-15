<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use WP_REST_Response;

/**
 * One public API route and the checks the original ran before its controller (specs/public-api.md §1, §2.3):
 * tenant header, rate limiters, authentication, captcha. The defaults are the most common row of the route
 * inventory: no authentication, global and strict limiters, no captcha.
 *
 * @immutable
 */
final class Route
{
    /** No `Authorization` header is read. */
    public const AUTH_NONE = 'none';

    /** `optionalAuthMiddleware`: a missing or invalid token makes the request anonymous (decision D4). */
    public const AUTH_OPTIONAL = 'optional';

    /** `authMiddleware`: a missing or invalid token answers 401 (decision D4). */
    public const AUTH_REQUIRED = 'required';

    /** @var Closure(ApiRequest): WP_REST_Response */
    public Closure $handler;

    /**
     * @param string                                $method     HTTP method (GET, POST, PUT, PATCH or DELETE).
     * @param string                                $path       Path under the namespace, a WordPress route regex;
     *                                                          parameters are single segments, `(?P<name>[^/]+)`.
     * @param Closure(ApiRequest): WP_REST_Response $handler    The controller.
     * @param string                                $auth       One of the AUTH_ constants.
     * @param list<string>                          $limiters   Limiter names, in the order the original applied
     *                                                          them.
     * @param bool                                  $captcha    Whether the captcha check runs (comment creation).
     * @param bool                                  $guestCache Whether anonymous 200 answers may be cached by
     *                                                          browsers and proxies (public GET reads).
     * @param bool                                  $rateEvents Whether a request can cost an outbound call (a
     *                                                          moderation, captcha, translation or GIF provider)
     *                                                          without creating a row of its own: without a
     *                                                          persistent object cache such requests are counted in
     *                                                          the rate events table (decision D88).
     * @param bool                                  $readLimited Whether the route lists comments (threads, replies,
     *                                                          nested trees): anonymous requests count against the
     *                                                          read limits per address (ReadLimiter, decision D140).
     * @throws InvalidArgumentException When the method or the auth mode is unknown (a programming error).
     */
    public function __construct(
        public string $method,
        public string $path,
        Closure $handler,
        public string $auth = self::AUTH_NONE,
        public array $limiters = [Limiter::GLOBAL, Limiter::STRICT],
        public bool $captcha = false,
        public bool $guestCache = false,
        public bool $rateEvents = false,
        public bool $readLimited = false
    ) {
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('Unknown method.');
        }
        if (!in_array($auth, [self::AUTH_NONE, self::AUTH_OPTIONAL, self::AUTH_REQUIRED], true)) {
            throw new InvalidArgumentException('Unknown authentication mode.');
        }
        $this->handler = $handler;
    }

    /**
     * Whether the route changes data. Without a persistent object cache only these are rate limited.
     */
    public function isWrite(): bool
    {
        return 'GET' !== $this->method;
    }

    /**
     * Whether the path has parameters. Literal paths are registered first, so they win over patterns of the same
     * shape as Express's declaration order made them win (specs/public-api.md §2.1).
     */
    public function hasParameters(): bool
    {
        return str_contains($this->path, '(?P<');
    }
}
