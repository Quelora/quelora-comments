<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Http\Admin;

use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Test-only admin routes with the paths and capabilities of real ones (specs/admin-api.md §1): one per area of
 * decision D47, a literal path declared after a pattern that also matches it, and a route that fails. Only `/jobs`
 * has a cloud policy (it stays local). Bodies are synthetic.
 */
final class AdminProbeController extends AdminController
{
    /**
     * Text of the exception the failing route throws; it must never reach the client or the log.
     */
    public const SECRET = 'SELECT * FROM wp_users WHERE user_email = "someone@example.org"';

    public function routes(): array
    {
        return [
            new AdminRoute(
                'PUT',
                '/client/update-cid',
                AdminCapability::SETTINGS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                function (WP_REST_Request $request): WP_REST_Response {
                    if (!AdminCid::accepts($request->get_param('cid'))) {
                        return AdminResponse::accessDenied();
                    }

                    return $this->json(['success' => true, 'client' => ['cid' => AdminCid::LOCAL]]);
                }
            ),
            // Declared before the literal `/jobs/logs`, which must still win.
            new AdminRoute(
                'GET',
                '/jobs/(?P<jobKey>[a-z-]+)',
                AdminCapability::JOBS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->json(['job' => $request['jobKey']])
            ),
            new AdminRoute(
                'GET',
                '/jobs/logs',
                AdminCapability::JOBS,
                fn (): WP_REST_Response => $this->json(['success' => true, 'logs' => []])
            ),
            new AdminRoute(
                'GET',
                '/jobs',
                AdminCapability::JOBS,
                fn (): WP_REST_Response => $this->json(['success' => true, 'jobs' => []]),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'GET',
                '/client/reports',
                AdminCapability::CONTENT,
                fn (): WP_REST_Response => $this->json(['success' => true, 'data' => ['reports' => []]])
            ),
            new AdminRoute(
                'GET',
                '/stats/get',
                AdminCapability::ANALYTICS,
                fn (): WP_REST_Response => $this->json(['totals' => ['comments' => 0]])
            ),
            new AdminRoute(
                'GET',
                '/client/explode',
                AdminCapability::CONTENT,
                static function (): WP_REST_Response {
                    throw new RuntimeException(self::SECRET);
                }
            ),
        ];
    }
}
