<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /health` (specs/public-api.md §7): the worker's handshake when it starts. The widget reads only whether the
 * answer is a 2xx, and every other request waits for it, so it answers at once: the tenant header is checked, no
 * limiter runs and nothing is read from the database.
 *
 * The original ran optional authentication here without using the result; it is skipped, which answers the same.
 * The body keeps the original's fields: `uptime` has no PHP equivalent (there is no long-running process) and is 0,
 * and `p2p_enabled` is false without the enterprise module.
 */
final class HealthController extends Controller
{
    /**
     * @param Clock $clock Source of `timestamp`.
     */
    public function __construct(private Clock $clock)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/health',
                fn (ApiRequest $request): WP_REST_Response => $this->json([
                    'status' => 'ok',
                    'uptime' => 0,
                    'timestamp' => $this->clock->milliseconds(),
                    'p2p_enabled' => false,
                ]),
                limiters: []
            ),
        ];
    }
}
