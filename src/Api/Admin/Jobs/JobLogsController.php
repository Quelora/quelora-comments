<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Jobs;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobRecord;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The execution log of the jobs screen (specs/admin-api.md J2 `GET /jobs/logs`; `manage_options`, decision D47):
 * the runs of the queue (JobLogQuery, JobRun), newest start first.
 *
 * `jobName` filters by job type; `status` by either vocabulary (JobRun::FILTERS), and an unknown status matches
 * nothing, as the original's equality filter did. `page` (1) and `limit` (50, at most 100) page the list.
 */
final class JobLogsController extends AdminController
{
    /** The page size when the request sets none. */
    public const DEFAULT_LIMIT = 50;

    private JobCatalog $catalog;

    /**
     * @param JobLogQuery     $runs    The queue's runs.
     * @param JobCatalog|null $catalog The jobs of the screen, for each run's queue; null for the plugin's own.
     */
    public function __construct(private JobLogQuery $runs, ?JobCatalog $catalog = null)
    {
        $this->catalog = $catalog ?? new JobCatalog();
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/jobs/logs',
                AdminCapability::JOBS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->logs($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * J2.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function logs(WP_REST_Request $request): WP_REST_Response
    {
        $page = ListPage::of($request->get_query_params(), self::DEFAULT_LIMIT);
        $type = Input::query($request, 'jobName');
        $type = '' === $type ? null : $type;
        $status = Input::query($request, 'status');
        $statuses = null === $status || '' === $status ? [] : self::statuses($status);

        $total = null === $statuses ? 0 : $this->runs->count($type, $statuses);
        $logs = null === $statuses || 0 === $total
            ? []
            : $this->runs->page($type, $statuses, $page->offset(), $page->limit);

        return $this->json([
            'logs' => array_map(fn (JobRecord $run): array => JobRun::log($run, $this->catalog), $logs),
            'total' => $total,
            'page' => $page->page,
            'limit' => $page->limit,
        ]);
    }

    /**
     * The stored statuses a status filter selects, or null for a status no run has.
     *
     * @return list<string>|null
     */
    private static function statuses(string $status): ?array
    {
        return array_key_exists($status, JobRun::FILTERS) ? JobRun::FILTERS[$status] : null;
    }
}
