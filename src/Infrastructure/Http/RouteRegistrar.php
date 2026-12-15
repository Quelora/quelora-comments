<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Closure;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registers the controllers' routes under `/wp-json/quelora/v1` (`rest_api_init`). Each route's permission
 * callback and callback go through RequestPipeline.
 */
final class RouteRegistrar
{
    /**
     * The REST namespace of the public API: the widget's `apiUrl` is `<site>/wp-json/quelora/v1`.
     */
    public const REST_NAMESPACE = 'quelora/v1';

    /** @var list<Controller> */
    private array $controllers = [];

    /** @var list<Closure(): list<Controller>> */
    private array $later = [];

    /**
     * @param RequestPipeline $pipeline The checks and the controller call.
     */
    public function __construct(private RequestPipeline $pipeline)
    {
    }

    /**
     * Adds a controller; its routes are registered on the next `rest_api_init`.
     */
    public function add(Controller $controller): void
    {
        $this->controllers[] = $controller;
    }

    /**
     * Adds the controllers a factory builds when the routes are registered: a request that never initialises the
     * REST API (a page view) never builds them (docs/performance.md).
     *
     * @param Closure(): list<Controller> $controllers
     */
    public function addLater(Closure $controllers): void
    {
        $this->later[] = $controllers;
    }

    /**
     * Registers every route (`rest_api_init`). Literal paths go first: WordPress takes the first route whose pattern
     * matches, and literal paths must win as they did in the original's declaration order.
     */
    public function register(): void
    {
        foreach ($this->later as $build) {
            array_push($this->controllers, ...$build());
        }
        $this->later = [];
        $literal = [];
        $patterned = [];
        foreach ($this->controllers as $controller) {
            foreach ($controller->routes() as $route) {
                if ($route->hasParameters()) {
                    $patterned[] = $route;
                } else {
                    $literal[] = $route;
                }
            }
        }
        foreach (array_merge($literal, $patterned) as $route) {
            register_rest_route(self::REST_NAMESPACE, $route->path, [
                'methods' => $route->method,
                // No `args`: WordPress would validate them before these checks, in its own error format (see Input).
                'args' => [],
                'permission_callback' =>
                    /** @param WP_REST_Request<array<string, mixed>> $request */
                    fn (WP_REST_Request $request): bool|WP_Error => $this->pipeline->admit($request, $route),
                'callback' =>
                    /** @param WP_REST_Request<array<string, mixed>> $request */
                    fn (WP_REST_Request $request): WP_REST_Response => $this->pipeline->handle($request, $route),
            ]);
        }
    }
}
