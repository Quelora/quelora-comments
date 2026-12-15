<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Stats;

use Quelora\Comments\Domain\Moderation\TokenUsage;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The language models' token consumption (specs/admin-api.md T4 `GET /stats/get/moderation-analytics`;
 * `moderate_comments`, decision D47).
 *
 * `cid` follows §0.3. The range is the request's (StatsRange), counted by whole UTC days, since usage is kept per
 * day (TokenUsage). `provider` and `taskType` filter the usage; absent, empty or `all` they do not.
 */
final class ModerationAnalyticsController extends AdminController
{
    /** The filter value that does not filter. */
    public const ALL = 'all';

    /**
     * @param TokenUsage $usage The recorded usage.
     * @param Clock      $clock Now, for the default range.
     */
    public function __construct(private TokenUsage $usage, private Clock $clock)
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
                '/stats/get/moderation-analytics',
                AdminCapability::ANALYTICS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->analytics($request),
                cloud: CloudPolicy::T4
            ),
        ];
    }

    /**
     * T4.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function analytics(WP_REST_Request $request): WP_REST_Response
    {
        $query = $request->get_query_params();
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $range = StatsRange::of($query['dateFrom'] ?? null, $query['dateTo'] ?? null, $this->clock->milliseconds());

        return $this->json(['success' => true] + $this->usage->usage(
            $range->firstDay(),
            $range->lastDay(),
            self::filter($query['provider'] ?? null),
            self::filter($query['taskType'] ?? null)
        ));
    }

    /**
     * A filter's value, or null for none.
     */
    private static function filter(mixed $value): ?string
    {
        return is_string($value) && '' !== $value && self::ALL !== $value ? $value : null;
    }
}
