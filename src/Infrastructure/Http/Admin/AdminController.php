<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use WP_REST_Response;

/**
 * Base of the admin API controllers (`src/Api/Admin/`). A controller lists its routes; AdminRouteRegistrar
 * registers them under `/quelora/v1/admin` behind AdminAccess.
 *
 * Bodies are plain JSON in the shapes of the original admin API, each endpoint with its own envelope
 * (specs/admin-api.md §0.5); no dictionary compression, no encrypted sub-objects.
 */
abstract class AdminController
{
    /**
     * The controller's routes.
     *
     * @return list<AdminRoute>
     */
    abstract public function routes(): array;

    /**
     * A JSON success body.
     *
     * @param mixed $data Arrays and scalars in the original's shape.
     */
    protected function json(mixed $data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response($data, $status);
    }

    /**
     * A handled error, `{"success": false, "error": "..."}`.
     */
    protected function error(int $status, string $error): WP_REST_Response
    {
        return AdminResponse::error($status, $error);
    }
}
