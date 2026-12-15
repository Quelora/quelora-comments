<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Http\Admin;

use WP_REST_Response;

/**
 * Error bodies of the admin API (specs/admin-api.md §0.6). Failures of the namespace's own checks (not logged in,
 * bad nonce, missing capability) are WordPress errors instead (AdminAccess).
 */
final class AdminResponse
{
    /** Message of unexpected failures: no exception text (paths, SQL) reaches the browser. */
    public const INTERNAL = 'Internal server error';

    /** Message of a refused `cid` (§0.3). */
    public const ACCESS_DENIED = 'Access denied';

    /**
     * A handled error, `{"success": false, "error": "..."}`.
     */
    public static function error(int $status, string $error): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'error' => $error], $status);
    }

    /**
     * A handled error of the routes whose original answered `{"message": "..."}` (posts writes, jobs): both keys,
     * so the UI finds the text under either (§0.6).
     */
    public static function message(int $status, string $message): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'error' => $message, 'message' => $message], $status);
    }

    /**
     * 403 for a `cid` other than the site's (§0.3).
     */
    public static function accessDenied(): WP_REST_Response
    {
        return self::error(403, self::ACCESS_DENIED);
    }

    /**
     * 500 for an unexpected exception.
     */
    public static function internal(): WP_REST_Response
    {
        return self::error(500, self::INTERNAL);
    }
}
