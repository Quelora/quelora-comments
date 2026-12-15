<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public;

use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\RateLimit\Limiter;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /config` (specs/public-api.md §3): the widget's remote configuration, fetched before anything else on every
 * page load that has no fresh cached copy.
 *
 * As in the original: tenant header, then the global limiter only, no authentication (an `Authorization` header is
 * ignored, the body is the same for everyone). Anonymous answers carry the guest caching headers, so a page cache or
 * CDN can serve it.
 */
final class ConfigController extends Controller
{
    /**
     * @param WidgetConfig $config Builds the body.
     */
    public function __construct(private WidgetConfig $config)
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
                '/config',
                fn (ApiRequest $request): WP_REST_Response => $this->json($this->config->body()),
                limiters: [Limiter::GLOBAL],
                guestCache: true
            ),
        ];
    }
}
