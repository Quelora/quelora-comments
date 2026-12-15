<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http;

use WP_REST_Response;

/**
 * The error bodies of the original API. There is no single envelope: each route answers with the shape its
 * original used (specs/public-api.md §2.7), and the widget reads them all (`json.message || json.error`).
 */
final class ErrorResponse
{
    /**
     * Message of shape C for unexpected failures: what the original's `globalErrorHandler` sends in production,
     * so no exception text (paths, SQL) ever reaches a visitor.
     */
    public const INTERNAL = 'Internal Server Error';

    /**
     * Shape A, `{"message": "..."}`: most controller validations.
     */
    public static function message(int $status, string $message): WP_REST_Response
    {
        return new WP_REST_Response(['message' => $message], $status);
    }

    /**
     * Shape B, `{"error": "..."}`: the tenant header check and a few controllers.
     */
    public static function error(int $status, string $error): WP_REST_Response
    {
        return new WP_REST_Response(['error' => $error], $status);
    }

    /**
     * Shape C, `{"error": {"message": "...", "status": n}}`: errors the original passed to `next(err)`. Routes
     * reproduce it with the original's own message where their section of the spec records one.
     */
    public static function failure(string $message, int $status = 500): WP_REST_Response
    {
        return new WP_REST_Response(['error' => ['message' => $message, 'status' => $status]], $status);
    }

    /**
     * Shape C for an unexpected exception.
     */
    public static function internal(): WP_REST_Response
    {
        return self::failure(self::INTERNAL);
    }

    /**
     * Shape D, a plain-text body (the rate limiters).
     *
     * @param array<string, string> $headers Extra headers.
     */
    public static function text(int $status, string $text, array $headers = []): RawResponse
    {
        return new RawResponse($text, $status, $headers);
    }
}
