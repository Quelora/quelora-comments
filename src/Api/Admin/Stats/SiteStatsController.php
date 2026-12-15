<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Stats;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileListQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\HourlyActivityQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\PostStatsQuery;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The dashboard's figures (specs/admin-api.md T1 `GET /stats/get`; `moderate_comments`, decision D47).
 *
 * - `cid` follows §0.3: absent, `all` or the site's names the site; another answers 403 `Access denied`.
 * - The range is the request's, as §3.4 reads it (StatsRange).
 * - `totalUsers` is the number of members, the profiles of WordPress users the users screen lists (decision D2),
 *   whatever the range, as the original counted every profile of the tenant.
 * - `totalPosts` counts the posts created in the range, whatever their deletion state, and `totalComments`,
 *   `totalLikes` and `totalShares` add up those posts' counters (the original's semantics, decision D54).
 * - `statsByHour` counts the interactions of each UTC hour of the range from the stored rows (HourlyActivityQuery).
 */
final class SiteStatsController extends AdminController
{
    /**
     * @param PostStatsQuery      $posts   Posts created in a range.
     * @param HourlyActivityQuery $hours   Interactions per hour.
     * @param ProfileListQuery    $members The members.
     * @param Clock               $clock   Now, for the default range.
     */
    public function __construct(
        private PostStatsQuery $posts,
        private HourlyActivityQuery $hours,
        private ProfileListQuery $members,
        private Clock $clock
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'GET',
                '/stats/get',
                AdminCapability::ANALYTICS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->stats($request),
                cloud: CloudPolicy::T1
            ),
        ];
    }

    /**
     * T1.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function stats(WP_REST_Request $request): WP_REST_Response
    {
        $query = $request->get_query_params();
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $range = StatsRange::of($query['dateFrom'] ?? null, $query['dateTo'] ?? null, $this->clock->milliseconds());
        $totals = $this->posts->totals($range->fromSql(), $range->toSql());

        return $this->json([
            'success' => true,
            'totalUsers' => $this->members->count(''),
            'totalPosts' => $totals['posts'],
            'totalComments' => $totals['comments'],
            'totalLikes' => $totals['likes'],
            'totalShares' => $totals['shares'],
            'statsByHour' => $this->hours->site($range->fromSql(), $range->toSql()),
            'dateRange' => $range->toJson(),
            'cids' => [AdminCid::LOCAL],
        ]);
    }
}
