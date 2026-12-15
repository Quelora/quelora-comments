<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Admin;

use RuntimeException;
use WP_REST_Response;

/**
 * A refused admin request (specs/gamification.md §6.1): a field that fails its check (400) or an id that names
 * nothing (404), with the text the route answers. The message is one of the routes' fixed texts, never input.
 */
final class Invalid extends RuntimeException
{
    /**
     * @param string $message The answer's text.
     * @param int    $status  400, 404, or 502 for a provider that failed.
     */
    public function __construct(string $message, private int $status = 400)
    {
        parent::__construct($message);
    }

    /**
     * A 404 for an id that names nothing.
     */
    public static function notFound(string $message): self
    {
        return new self($message, 404);
    }

    /**
     * The answer, `{"success": false, "message": "<text>", "error": "<same text>"}` (specs/admin-api.md §0.6).
     */
    public function response(): WP_REST_Response
    {
        $message = $this->getMessage();

        return new WP_REST_Response(['success' => false, 'message' => $message, 'error' => $message], $this->status);
    }
}
