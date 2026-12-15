<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http;

use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\RequestPipeline;
use Quelora\Comments\Infrastructure\Http\Route;
use Quelora\Comments\Infrastructure\Http\RouteRegistrar;
use ReflectionClass;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Controllers added with RouteRegistrar::addLater() are built when the REST API starts, once, and never on a request
 * that does not start it, such as a page view (docs/performance.md).
 */
final class LazyRoutesTest extends WP_UnitTestCase
{
    private const PROBE_ROUTE = '/quelora/v1/lazy-probe';

    public function tear_down(): void
    {
        $GLOBALS['wp_rest_server'] = null;
        parent::tear_down();
    }

    public function test_controllers_added_later_are_built_once_when_the_rest_api_starts(): void
    {
        // Routes are only registered here: no request goes through the pipeline.
        $pipeline = (new ReflectionClass(RequestPipeline::class))->newInstanceWithoutConstructor();
        $registrar = new RouteRegistrar($pipeline);
        $built = 0;
        $registrar->addLater(function () use (&$built): array {
            ++$built;

            return [
                new class extends Controller {
                    public function routes(): array
                    {
                        return [new Route('GET', '/lazy-probe', fn (): WP_REST_Response => $this->json([]))];
                    }
                },
            ];
        });
        add_action('rest_api_init', [$registrar, 'register']);

        $this->assertSame(0, $built, 'Nothing is built before the REST API starts.');

        $GLOBALS['wp_rest_server'] = null;
        $this->assertArrayHasKey(self::PROBE_ROUTE, rest_get_server()->get_routes());
        $this->assertSame(1, $built);

        // The REST server starts again (as in the next test request): the controllers are not built again.
        $GLOBALS['wp_rest_server'] = null;
        $this->assertArrayHasKey(self::PROBE_ROUTE, rest_get_server()->get_routes());
        $this->assertSame(1, $built);
    }
}
