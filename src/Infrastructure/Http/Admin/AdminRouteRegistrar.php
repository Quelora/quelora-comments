<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use Closure;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registers the admin controllers' routes under `/wp-json/quelora/v1/admin` (`rest_api_init`): each original path
 * `P` at `admin` + `P` (specs/admin-api.md §0.1), with AdminAccess as permission callback.
 *
 * The same routes are registered in both modes (specs/cloud-mode.md §3.1 item 2). Each request first asks the cloud
 * dispatch, which answers in cloud mode with the route's cloud policy; when it does not answer, the local controller
 * does.
 */
final class AdminRouteRegistrar
{
    /** The REST namespace, shared with the public API. */
    private const REST_NAMESPACE = 'quelora/v1';

    /** @var list<AdminController> */
    private array $controllers = [];

    /** @var list<Closure(): list<AdminController>> */
    private array $later = [];

    /** @var Closure(string): void */
    private Closure $report;

    /** @var (Closure(AdminRoute, WP_REST_Request<array<string, mixed>>): ?WP_REST_Response)|null */
    private ?Closure $cloud;

    /**
     * @param AdminAccess                                                                       $access The
     *        namespace's checks.
     * @param Closure(string): void                                                             $report Receives a
     *        line about an unexpected exception (error_log).
     * @param (Closure(AdminRoute, WP_REST_Request<array<string, mixed>>): ?WP_REST_Response)|null $cloud  The cloud
     *        mode's answer of a route, or null for the local controller's.
     */
    public function __construct(private AdminAccess $access, Closure $report, ?Closure $cloud = null)
    {
        $this->report = $report;
        $this->cloud = $cloud;
    }

    /**
     * Adds a controller; its routes are registered on the next `rest_api_init`.
     */
    public function add(AdminController $controller): void
    {
        $this->controllers[] = $controller;
    }

    /**
     * Adds the controllers a factory builds when the routes are registered: a request that never initialises the
     * REST API (a page view) never builds them (docs/performance.md).
     *
     * @param Closure(): list<AdminController> $controllers
     */
    public function addLater(Closure $controllers): void
    {
        $this->later[] = $controllers;
    }

    /**
     * Registers every route. Literal paths go first: WordPress takes the first route whose pattern matches, and
     * literal paths must win as they did in the original's declaration order (`/jobs/logs` before `/jobs/:jobKey`).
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
            register_rest_route(self::REST_NAMESPACE, '/admin' . $route->path, [
                'methods' => $route->method,
                // No `args`: WordPress would validate them in its own error format; controllers answer as §0.6 says.
                'args' => [],
                'permission_callback' =>
                    /** @param WP_REST_Request<array<string, mixed>> $request */
                    fn (WP_REST_Request $request): bool|WP_Error => $this->access->check(
                        $request,
                        $route->capability,
                        $route->allows
                    ),
                'callback' =>
                    /** @param WP_REST_Request<array<string, mixed>> $request */
                    fn (WP_REST_Request $request): WP_REST_Response => $this->handle($request, $route),
                // The admin routes are the wp-admin app's, not part of the public index of the namespace.
                'show_in_index' => false,
            ]);
        }
    }

    /**
     * Runs the cloud policy in cloud mode, the controller otherwise. An unexpected exception answers
     * `500 {"success":false,"error":"Internal server error"}` (§0.6), never the exception text.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function handle(WP_REST_Request $request, AdminRoute $route): WP_REST_Response
    {
        try {
            $answer = null === $this->cloud ? null : ($this->cloud)($route, $request);

            return $answer ?? ($route->handler)($request);
        } catch (Throwable $exception) {
            // The class and place only: exception messages may quote user input.
            ($this->report)(sprintf(
                'Quelora Comments: %1$s at %2$s:%3$d answering %4$s /admin%5$s',
                get_class($exception),
                $exception->getFile(),
                $exception->getLine(),
                $route->method,
                $route->path
            ));

            return AdminResponse::internal();
        }
    }
}
