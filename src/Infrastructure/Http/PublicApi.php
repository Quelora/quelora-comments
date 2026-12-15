<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use Closure;
use Quelora\Comments\Infrastructure\Http\Access\CorsPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use WP_Error;
use WP_REST_Request;

/**
 * The public API's WordPress hooks: route registration, and the three places where the original's responses
 * differ from what WordPress would send on its own.
 *
 * - Check failures carry the original body out of the permission callback (Rejection).
 * - A body that is not valid JSON answers as Express's `body-parser` error did through the original's error
 *   handler, before any other check: WordPress finds it before the permission callback runs.
 * - Plain-text bodies and 304s are sent as is, not JSON-encoded (RawResponse).
 * - JSON is encoded as the original's `JSON.stringify()` wrote it: slashes and non-ASCII characters unescaped, so
 *   bodies are byte for byte the original's.
 *
 * It also limits core's CORS headers on the namespace to the site's own origins (CorsPolicy, decision D140).
 */
final class PublicApi
{
    /**
     * @param RouteRegistrar  $routes The routes.
     * @param CorsPolicy|null $cors   Who may read the namespace cross-origin; null leaves core's CORS headers as
     *                                they are.
     */
    public function __construct(private RouteRegistrar $routes, private ?CorsPolicy $cors = null)
    {
    }

    /**
     * Adds a controller to the API.
     */
    public function add(Controller $controller): void
    {
        $this->routes->add($controller);
    }

    /**
     * Adds the controllers a factory builds on `rest_api_init` (RouteRegistrar::addLater()).
     *
     * @param Closure(): list<Controller> $controllers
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
        add_filter('rest_request_after_callbacks', [$this, 'afterCallbacks'], 10, 3);
        add_filter('rest_pre_serve_request', [$this, 'serve'], 10, 3);
        add_filter('rest_json_encode_options', [$this, 'jsonOptions'], 10, 2);
        $this->cors?->register();
    }

    /**
     * Removes the hooks (tests build several APIs in one process).
     */
    public function unregister(): void
    {
        remove_action('rest_api_init', [$this->routes, 'register']);
        remove_filter('rest_request_after_callbacks', [$this, 'afterCallbacks']);
        remove_filter('rest_pre_serve_request', [$this, 'serve']);
        remove_filter('rest_json_encode_options', [$this, 'jsonOptions']);
        $this->cors?->unregister();
    }

    /**
     * Puts a check's original answer in place of its Rejection, and the original's answer in place of WordPress's
     * malformed JSON error (`rest_request_after_callbacks`).
     *
     * @param mixed                                 $response What the route produced.
     * @param mixed                                 $handler  The matched route handler (unused).
     * @param WP_REST_Request<array<string, mixed>> $request  The request.
     */
    public function afterCallbacks(mixed $response, mixed $handler, WP_REST_Request $request): mixed
    {
        unset($handler);
        $malformed = $response instanceof WP_Error && 'rest_invalid_json' === $response->get_error_code();
        // The admin API keeps WordPress's error, whose message its client reads (specs/admin-api.md §0.6).
        if ($malformed && $this->ours($request) && !AdminAccess::covers($request->get_route())) {
            // Express answered `{"error":{"message":"Internal Server Error","status":400}}`: the production error
            // handler hides the parser's message but keeps its status.
            return ErrorResponse::failure(ErrorResponse::INTERNAL, 400);
        }

        return Rejection::unwrap($response);
    }

    /**
     * Sends a RawResponse's body unencoded (`rest_pre_serve_request`); its headers and status are already sent.
     *
     * Parameters are loosely typed because other plugins' callbacks on the same filter may return anything.
     *
     * @param mixed                                 $served  Whether another callback served the request.
     * @param mixed                                 $result  The response.
     * @param WP_REST_Request<array<string, mixed>> $request The request.
     */
    public function serve(mixed $served, mixed $result, WP_REST_Request $request): mixed
    {
        if ($served || !$result instanceof RawResponse) {
            return $served;
        }
        $status = $result->get_status();
        if ('HEAD' !== $request->get_method() && 304 !== $status && 204 !== $status) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text with a text/plain type.
            echo $result->body();
        }

        return true;
    }

    /**
     * JSON flags of the API's answers (`rest_json_encode_options`).
     *
     * @param mixed                                 $options Flags so far (an integer unless a callback broke it).
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function jsonOptions(mixed $options, WP_REST_Request $request): mixed
    {
        if (!is_int($options) || !$this->ours($request)) {
            return $options;
        }

        return $options | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    }

    /**
     * Whether the request is for this API (`/quelora/v1` and below).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function ours(WP_REST_Request $request): bool
    {
        $base = '/' . RouteRegistrar::REST_NAMESPACE;
        // Without regard to case, as WordPress matches routes (security review S-23).
        $route = strtolower($request->get_route());

        return $base === $route || str_starts_with($route, $base . '/');
    }
}
