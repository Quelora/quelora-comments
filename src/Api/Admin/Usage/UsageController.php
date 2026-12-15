<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Usage;

use Quelora\Comments\Admin\Usage\TopReaders;
use Quelora\Comments\Admin\Usage\UsageReport;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The Usage tab (stage 10, specs/usage-capacity.md §4.1), answered by WordPress in every mode (policy local): in cloud
 * mode the site's own measures are those that still apply (the admin routes, the job queue and WP-Cron).
 *
 * - `GET /usage` (`manage_options`): `{"success": true, "mode", "sampleRate", "retentionDays", "days": [...],
 *   "families": [...], "week": {...}, "facts": {...}, "queue": {...}, "advice": [...], "memoryShare",
 *   "thresholds": {...}}` (UsageReport::body()).
 * - `GET /usage/readers?window=hour|day|week` (`manage_options`, default `day`): the top readers of stage 10.4,
 *   `{"success": true, "window", "since", "retentionSeconds", "counting", "windows": {...}, "readers": [{"address",
 *   "reads", "lastSeen", "blocked"}]}` (TopReaders::body()); 400 `invalid_window`. Blocking goes through the access
 *   settings' `POST /settings/access/block-list` (task 6.9).
 */
final class UsageController extends AdminController
{
    public function __construct(private UsageReport $report, private TopReaders $readers)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/usage',
                AdminCapability::USAGE,
                fn (): WP_REST_Response => $this->json($this->report->body()),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'GET',
                '/usage/readers',
                AdminCapability::USAGE,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->readers($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function readers(WP_REST_Request $request): WP_REST_Response
    {
        $window = Input::query($request, 'window') ?? TopReaders::DEFAULT_WINDOW;
        if (!TopReaders::valid($window)) {
            return $this->json([
                'success' => false,
                'code' => 'invalid_window',
                'error' => 'window must be hour, day or week.',
            ], 400);
        }

        return $this->json($this->readers->body($window));
    }
}
