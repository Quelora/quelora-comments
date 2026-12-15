<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use Closure;
use WP_Error;
use WP_REST_Request;

/**
 * The admin API's WordPress hooks: its routes, and a gate that authenticates every request under
 * `/quelora/v1/admin` before any route's own permission callback, so the whole namespace requires a logged-in user
 * and the REST nonce even for a route registered by other means.
 */
final class AdminApi
{
    /**
     * @param AdminRouteRegistrar $routes The routes.
     * @param AdminAccess         $access The namespace's checks.
     */
    public function __construct(private AdminRouteRegistrar $routes, private AdminAccess $access)
    {
    }

    /**
     * Adds a controller to the API.
     */
    public function add(AdminController $controller): void
    {
        $this->routes->add($controller);
    }

    /**
     * Adds the controllers a factory builds on `rest_api_init` (AdminRouteRegistrar::addLater()).
     *
     * @param Closure(): list<AdminController> $controllers
     */
    public function addLater(Closure $controllers): void
    {
        $this->routes->addLater($controllers);
    }

    /**
     * Hooks the API into WordPress.
     */
    public function register(): void
    {
        add_action('rest_api_init', [$this->routes, 'register']);
        add_filter('rest_request_before_callbacks', [$this, 'gate'], 10, 3);
    }

    /**
     * Removes the hooks (tests build several APIs in one process).
     */
    public function unregister(): void
    {
        remove_action('rest_api_init', [$this->routes, 'register']);
        remove_filter('rest_request_before_callbacks', [$this, 'gate']);
    }

    /**
     * Refuses an admin API request that fails AdminAccess::authenticate() (`rest_request_before_callbacks`, which
     * runs before the permission callback). The refusal wins over a parameter error WordPress found, so anonymous
     * callers learn nothing about a route's input.
     *
     * Parameters are loosely typed because other plugins' callbacks on the same filter may return anything.
     *
     * @param mixed                                 $response Null, or an error WordPress or another callback set.
     * @param mixed                                 $handler  The matched route handler (unused).
     * @param WP_REST_Request<array<string, mixed>> $request  The request.
     */
    public function gate(mixed $response, mixed $handler, WP_REST_Request $request): mixed
    {
        unset($handler);
        if (!AdminAccess::covers($request->get_route())) {
            return $response;
        }
        $authenticated = $this->access->authenticate($request);

        return $authenticated instanceof WP_Error ? $authenticated : $response;
    }
}
