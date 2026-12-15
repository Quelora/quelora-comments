<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud;

use Quelora\Comments\Infrastructure\Http\ErrorResponse;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * Closes the site's own public API in cloud mode (decision D96, specs/cloud-mode.md §6.3): the widget talks to the
 * cloud, and the local community tables stay as they were at the switch, so no widget route may read or write them
 * any more. A page cached before the switch still points its widget at the site: every route but `GET /health`
 * answers 503, shape C, not cached, asking for a reload, before any other check (no limiter counts it, no token is
 * read). Local and migrating mode are unchanged: the gate reads the autoloaded mode option and nothing else.
 */
final class LocalApiGate
{
    /** The answer's text. */
    public const MESSAGE = 'Comments on this site are served by Quelora Cloud now. Reload the page.';

    public function __construct(private CloudMode $mode)
    {
    }

    /**
     * The refusal of a route in cloud mode, or null when the route answers.
     */
    public function refusal(Route $route): ?WP_REST_Response
    {
        if (CloudMode::CLOUD !== $this->mode->current() || ('GET' === $route->method && '/health' === $route->path)) {
            return null;
        }
        $response = ErrorResponse::failure(self::MESSAGE, 503);
        $response->header('Cache-Control', 'no-store');

        return $response;
    }
}
