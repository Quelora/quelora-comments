<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use Closure;
use InvalidArgumentException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * One admin API route: method, path under `/quelora/v1/admin`, the capability it requires and its handler
 * (specs/admin-api.md §0.1, §0.2). The path is the original's path `P` as a WordPress route regex, for example
 * `/client/posts` or `/jobs/(?P<jobKey>[a-z-]+)`; the handler runs only for users with the capability.
 *
 * A route about one object may add a check of that object (`$allows`), such as `edit_post` on the post a request
 * names (decision D47); it runs after the capability, and a refusal answers like a missing capability.
 *
 * `$cloud` is what the route does in cloud mode (CloudPolicy, specs/cloud-mode.md §3.2): its route ID in the policy
 * table, or CloudPolicy::LOCAL. A route without one is refused in cloud mode; the capability and the object check run
 * first in both modes.
 *
 * @immutable
 */
final class AdminRoute
{
    /** @var Closure(WP_REST_Request<array<string, mixed>>): WP_REST_Response */
    public Closure $handler;

    /** @var (Closure(WP_REST_Request<array<string, mixed>>): bool)|null */
    public ?Closure $allows;

    /** The route's cloud policy (CloudPolicy), or null when it has none. */
    public ?string $cloud;

    /**
     * @param string                                                           $method     GET, POST, PUT, PATCH or
     *                                                                                     DELETE.
     * @param string                                                           $path       The original's path, as a
     *                                                                                     route regex.
     * @param string                                                           $capability An AdminCapability.
     * @param Closure(WP_REST_Request<array<string, mixed>>): WP_REST_Response $handler    The controller.
     * @param (Closure(WP_REST_Request<array<string, mixed>>): bool)|null      $allows     Whether the current user
     *                                                                                     may act on the object the
     *                                                                                     request names.
     * @param string|null                                                      $cloud      Its cloud policy
     *                                                                                     (CloudPolicy).
     * @throws InvalidArgumentException When the method is unknown or the path does not start with `/` (programming
     *                                  errors).
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $capability,
        Closure $handler,
        ?Closure $allows = null,
        ?string $cloud = null
    ) {
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('Unknown method.');
        }
        if (!str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Admin paths start with a slash.');
        }
        $this->handler = $handler;
        $this->allows = $allows;
        $this->cloud = $cloud;
    }

    /**
     * Whether the path has parameters; literal paths are registered first (see AdminRouteRegistrar).
     */
    public function hasParameters(): bool
    {
        return str_contains($this->path, '(?P<');
    }
}
