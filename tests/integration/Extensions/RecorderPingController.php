<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Extensions;

use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * A public route a test extension adds (specs/gamification.md §11.1 item 3): `GET /recorder/ping`.
 */
final class RecorderPingController extends Controller
{
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/recorder/ping',
                fn (ApiRequest $request): WP_REST_Response => $this->json(['pong' => true]),
                limiters: []
            ),
        ];
    }
}
