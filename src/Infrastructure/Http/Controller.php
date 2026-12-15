<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_REST_Response;

/**
 * Base of the public API controllers (`src/Api/Public/`). A controller lists its routes; RouteRegistrar registers
 * them under `quelora/v1` and RequestPipeline runs their checks before the handler.
 *
 * Bodies are plain JSON in the original's field names: the original's `{data, dictionary}` compression is not
 * reproduced (specs/public-api.md §2.8), and a success body must never carry a top-level `data` object, which the
 * widget would unwrap. Input helpers are in Input, ids and dates in Input and ApiDate, pages in KeysetPage.
 */
abstract class Controller
{
    /**
     * The controller's routes.
     *
     * @return list<Route>
     */
    abstract public function routes(): array;

    /**
     * A JSON success body.
     *
     * @param mixed $data Arrays and scalars as the original's `res.json()` received them.
     */
    protected function json(mixed $data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response($data, $status);
    }

    /**
     * An error of shape A, `{"message": "..."}`.
     */
    protected function message(int $status, string $message): WP_REST_Response
    {
        return ErrorResponse::message($status, $message);
    }

    /**
     * An error of shape B, `{"error": "..."}`.
     */
    protected function error(int $status, string $error): WP_REST_Response
    {
        return ErrorResponse::error($status, $error);
    }

    /**
     * An error of shape C, `{"error": {"message": "...", "status": n}}`.
     */
    protected function failure(string $message, int $status = 500): WP_REST_Response
    {
        return ErrorResponse::failure($message, $status);
    }
}
