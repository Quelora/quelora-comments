<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\Admin;

use Quelora\Comments\Api\Admin\Cloud\CloudAdminDispatch;
use Quelora\Comments\Cloud\Admin\CloudAdminProxy;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Http\Admin\AdminAccess;
use Quelora\Comments\Infrastructure\Http\Admin\AdminApi;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRouteRegistrar;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The admin namespace (`/quelora/v1/admin`): every request needs a logged-in user and the REST nonce, and each route
 * its capability (specs/admin-api.md §0.2, decision D47). Routes are AdminProbeController's.
 */
final class AdminApiTest extends WP_UnitTestCase
{
    /** A route of each area, as method and path under the namespace. */
    private const SETTINGS = ['PUT', '/client/update-cid'];

    private const JOBS = ['GET', '/jobs'];

    private const JOB_LOGS = ['GET', '/jobs/logs'];

    private const CONTENT = ['GET', '/client/reports'];

    private const ANALYTICS = ['GET', '/stats/get'];

    private ?AdminApi $api = null;

    /**
     * Lines the registrar reported (error_log in production).
     *
     * @var list<string>
     */
    private array $reports = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->withoutTheLoadedPluginsAdminApi();
        $access = new AdminAccess();
        $registrar = new AdminRouteRegistrar(
            $access,
            function (string $line): void {
                $this->reports[] = $line;
            },
            // The plugin's dispatch, with an adapter that must never be built: no probe route has a cloud policy.
            fn (AdminRoute $route, WP_REST_Request $request): ?WP_REST_Response => (new CloudAdminDispatch(
                new CloudMode(new WordPressOptionStore()),
                function (): CloudAdminProxy {
                    $this->fail('A route without a policy builds no adapter.');
                }
            ))->answer($route, $request)
        );
        $this->api = new AdminApi($registrar, $access);
        $this->api->add(new AdminProbeController());
        $this->api->register();
        $GLOBALS['wp_rest_server'] = null;
    }

    public function tear_down(): void
    {
        $this->api?->unregister();
        $GLOBALS['wp_rest_server'] = null;
        parent::tear_down();
    }

    public function test_a_moderator_reaches_moderation_and_analytics_but_not_settings_or_jobs(): void
    {
        $this->logIn('editor');

        $this->assertSame(200, $this->call(self::CONTENT)->get_status());
        $this->assertSame(200, $this->call(self::ANALYTICS)->get_status());
        foreach ([self::SETTINGS, self::JOBS, self::JOB_LOGS] as $route) {
            $this->assertRefused(403, $this->call($route), implode(' ', $route));
        }
    }

    public function test_an_administrator_reaches_every_area(): void
    {
        $this->logIn('administrator');

        foreach ([self::SETTINGS, self::JOBS, self::JOB_LOGS, self::CONTENT, self::ANALYTICS] as $route) {
            $this->assertSame(200, $this->call($route)->get_status(), implode(' ', $route));
        }
    }

    public function test_anonymous_requests_and_subscribers_are_refused(): void
    {
        foreach ([self::SETTINGS, self::JOBS, self::CONTENT, self::ANALYTICS] as $route) {
            $this->assertRefused(401, $this->call($route), 'Anonymous ' . implode(' ', $route));
        }

        $this->logIn('subscriber');
        foreach ([self::SETTINGS, self::JOBS, self::CONTENT, self::ANALYTICS] as $route) {
            $this->assertRefused(403, $this->call($route), 'Subscriber ' . implode(' ', $route));
        }
    }

    public function test_the_rest_nonce_is_required(): void
    {
        $this->logIn('administrator');

        $this->assertRefused(403, $this->call(self::CONTENT, nonce: null), 'Without a nonce.');
        $this->assertRefused(403, $this->call(self::CONTENT, nonce: 'abc123'), 'With a wrong nonce.');
        $this->assertRefused(
            403,
            $this->call(self::CONTENT, nonce: wp_create_nonce('another-action')),
            'With the nonce of another action.'
        );

        $request = new WP_REST_Request('GET', '/quelora/v1/admin/client/reports');
        $request->set_query_params(['_wpnonce' => wp_create_nonce('wp_rest')]);
        $this->assertSame(200, rest_do_request($request)->get_status(), 'The nonce may come as `_wpnonce`.');
    }

    public function test_every_route_of_the_namespace_is_gated(): void
    {
        add_action('rest_api_init', static function (): void {
            register_rest_route('quelora/v1', '/admin/raw', [
                'methods' => 'GET',
                'permission_callback' => '__return_true',
                'callback' => static fn (): WP_REST_Response => new WP_REST_Response(['raw' => true]),
            ]);
        });

        $this->assertRefused(401, $this->call(['GET', '/raw']), 'A route registered without the registrar.');
        $this->assertRefused(
            401,
            rest_do_request(new WP_REST_Request('GET', '/QUELORA/v1/Admin/raw')),
            'WordPress matches routes without regard to case.'
        );
        $this->logIn('subscriber');
        $this->assertRefused(403, $this->call(['GET', '/raw'], nonce: null), 'Logged in, without a nonce.');
        $this->assertSame(200, $this->call(['GET', '/raw'])->get_status(), 'Its own permission callback decides.');
    }

    public function test_the_refusal_comes_before_input_errors(): void
    {
        $request = new WP_REST_Request('PUT', '/quelora/v1/admin/client/update-cid');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body('{"cid":');

        $this->assertRefused(401, rest_do_request($request), 'Anonymous callers learn nothing about the input.');

        $this->logIn('administrator');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $response = rest_do_request($request);
        $this->assertSame(400, $response->get_status());
        $this->assertSame(
            'rest_invalid_json',
            $response->get_data()['code'] ?? null,
            'WordPress\'s error, whose message the admin client shows, not the public API\'s shape C.'
        );
    }

    public function test_literal_paths_win_over_patterns(): void
    {
        $this->logIn('administrator');

        $this->assertSame(['success' => true, 'logs' => []], $this->call(self::JOB_LOGS)->get_data());
        $this->assertSame(['job' => 'purge'], $this->call(['GET', '/jobs/purge'])->get_data());
    }

    public function test_only_this_sites_cid_is_accepted(): void
    {
        foreach ([null, '', 'all', 'null', 'local'] as $cid) {
            $this->assertTrue(AdminCid::accepts($cid), var_export($cid, true));
        }
        foreach (['QU-TEST0001-ABCDE', 'LOCAL', 'new_client', 0, ['local']] as $cid) {
            $this->assertFalse(AdminCid::accepts($cid), var_export($cid, true));
        }
        $this->assertTrue(AdminCid::accepts('new_client', ['new_client']));

        $this->logIn('administrator');
        $response = $this->call(self::SETTINGS, ['cid' => 'QU-TEST0001-ABCDE']);
        $this->assertSame(403, $response->get_status());
        $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data());
        $this->assertSame(
            ['success' => true, 'client' => ['cid' => 'local']],
            $this->call(self::SETTINGS, ['cid' => 'local'])->get_data()
        );
    }

    public function test_an_unexpected_failure_answers_500_without_details(): void
    {
        $this->logIn('administrator');

        $response = $this->call(['GET', '/client/explode']);

        $this->assertSame(500, $response->get_status());
        $this->assertSame(['success' => false, 'error' => 'Internal server error'], $response->get_data());
        $this->assertCount(1, $this->reports);
        $this->assertStringContainsString('RuntimeException', $this->reports[0]);
        $this->assertStringContainsString('GET /admin/client/explode', $this->reports[0]);
        $this->assertStringNotContainsString(AdminProbeController::SECRET, $this->reports[0]);
    }

    public function test_in_cloud_mode_a_route_without_a_policy_is_refused_after_its_capability(): void
    {
        update_option(OptionNames::MODE, 'cloud');
        $this->logIn('editor');
        $this->assertRefused(403, $this->call(self::SETTINGS, ['cid' => 'local']), 'The capability comes first.');

        $this->logIn('administrator');
        $refused = $this->call(self::SETTINGS, ['cid' => 'local']);
        $local = $this->call(self::JOBS);

        $this->assertSame(501, $refused->get_status());
        $this->assertSame(['success' => false, 'error' => 'Not available in cloud mode'], $refused->get_data());
        $this->assertSame([200, ['success' => true, 'jobs' => []]], [$local->get_status(), $local->get_data()]);
    }

    public function test_the_routes_are_not_listed_in_the_namespace_index(): void
    {
        $routes = rest_do_request(new WP_REST_Request('GET', '/quelora/v1'))->get_data()['routes'] ?? [];

        $this->assertIsArray($routes);
        $this->assertSame([], array_filter(
            array_keys($routes),
            static fn (string $route): bool => AdminAccess::covers($route)
        ));
    }

    private function logIn(string $role): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => $role]));
    }

    /**
     * Dispatches a request to the admin namespace, with the current user's REST nonce unless told otherwise.
     *
     * @param array{0: string, 1: string} $route  Method and path under `/quelora/v1/admin`.
     * @param array<string, mixed>|null   $body   JSON body.
     * @param string|null                 $nonce  The `X-WP-Nonce` header; null sends none.
     */
    private function call(array $route, ?array $body = null, ?string $nonce = 'current'): WP_REST_Response
    {
        $request = new WP_REST_Request($route[0], '/quelora/v1/admin' . $route[1]);
        if ('current' === $nonce) {
            $nonce = wp_create_nonce('wp_rest');
        }
        if (null !== $nonce) {
            $request->set_header('X-WP-Nonce', $nonce);
        }
        if (null !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    }

    private function assertRefused(int $status, WP_REST_Response $response, string $message): void
    {
        $this->assertSame($status, $response->get_status(), $message);
        $this->assertSame('rest_forbidden', $response->get_data()['code'] ?? null, $message);
    }

    /**
     * Unhooks the admin API of the plugin the test suite loaded, so the routes and the gate under test are this
     * test's. WP_UnitTestCase restores the hooks after the test.
     */
    private function withoutTheLoadedPluginsAdminApi(): void
    {
        global $wp_filter;
        foreach (['rest_api_init', 'rest_request_before_callbacks'] as $hook) {
            foreach ($wp_filter[$hook]->callbacks ?? [] as $priority => $callbacks) {
                foreach ($callbacks as $callback) {
                    $function = $callback['function'];
                    if (
                        is_array($function)
                        && ($function[0] instanceof AdminRouteRegistrar || $function[0] instanceof AdminApi)
                    ) {
                        remove_action($hook, $function, $priority);
                    }
                }
            }
        }
    }
}
