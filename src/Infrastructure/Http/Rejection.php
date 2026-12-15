<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_Error;
use WP_REST_Response;

/**
 * Carries a check's response (400, 401, 403, 429…) out of a permission callback.
 *
 * WordPress turns a permission failure into its own `{"code", "message", "data"}` body, but the widget expects the
 * original's bodies. The permission callback therefore returns this error, holding the original response, and the
 * `rest_request_after_callbacks` filter puts the response back before WordPress converts the error.
 */
final class Rejection
{
    private const CODE = 'quelora_rejected';

    /**
     * The error a permission callback returns for the response.
     */
    public static function wrap(WP_REST_Response $response): WP_Error
    {
        return new WP_Error(self::CODE, 'Rejected.', ['status' => $response->get_status(), 'response' => $response]);
    }

    /**
     * The response held by one of these errors, or the result unchanged (`rest_request_after_callbacks`).
     *
     * @param mixed $result What the route produced.
     */
    public static function unwrap(mixed $result): mixed
    {
        if (!$result instanceof WP_Error || self::CODE !== $result->get_error_code()) {
            return $result;
        }
        $data = $result->get_error_data(self::CODE);

        return is_array($data) && ($data['response'] ?? null) instanceof WP_REST_Response
            ? $data['response']
            : ErrorResponse::internal();
    }
}
