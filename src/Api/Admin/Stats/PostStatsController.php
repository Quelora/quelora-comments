<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Stats;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\HourlyActivityQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Stats\PostStatsQuery;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The post analytics screen (specs/admin-api.md T2 `GET /stats/get/posts/list`, T3 `GET /stats/get/post/:entity`;
 * `moderate_comments`, decision D47). `cid` follows §0.3 on both; the range is the request's (StatsRange).
 *
 * - T2 pages the active posts created in the range, sorted by one of PostStatsQuery::SORT_COLUMNS (`viewsCount`
 *   when the column is missing or not one of them; the original sorted by any field name it was given) in the
 *   direction of `sortOrder` (`asc`, else descending), `_id` in the same direction breaking ties. A post without a
 *   title answers the original's `(Sin título)`. Pages hold at most 100 posts (ListPage).
 * - T3 answers 400 `Invalid entity ID` for an entity that is not 24 hexadecimal characters, 404 `Post not found` for
 *   an unknown one (in any deletion state, it is found), then the post's counters and its interactions per UTC hour
 *   of the range (HourlyActivityQuery). `geoStats` is always empty: geolocation is not ported (decision D48).
 */
final class PostStatsController extends AdminController
{
    /** T2's sort column when the request names none or an unknown one. */
    public const DEFAULT_SORT = 'viewsCount';

    /** The original's title of a post without one. */
    public const UNTITLED = '(Sin título)';

    /**
     * @param PostStatsQuery      $stats Posts created in a range.
     * @param PostRepository      $posts Posts by entity.
     * @param HourlyActivityQuery $hours Interactions per hour.
     * @param Clock               $clock Now, for the default range.
     */
    public function __construct(
        private PostStatsQuery $stats,
        private PostRepository $posts,
        private HourlyActivityQuery $hours,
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
                '/stats/get/posts/list',
                AdminCapability::ANALYTICS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::T2
            ),
            new AdminRoute(
                'GET',
                '/stats/get/post/(?P<entity>[^/]+)',
                AdminCapability::ANALYTICS,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->post($request),
                cloud: CloudPolicy::T3
            ),
        ];
    }

    /**
     * T2.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function list(WP_REST_Request $request): WP_REST_Response
    {
        $query = $request->get_query_params();
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $range = StatsRange::of($query['dateFrom'] ?? null, $query['dateTo'] ?? null, $this->clock->milliseconds());
        $page = ListPage::of($query);
        $sortBy = $query['sortBy'] ?? null;
        $sortColumn = in_array($sortBy, PostStatsQuery::SORT_COLUMNS, true) ? (string) $sortBy : self::DEFAULT_SORT;
        $ascending = 'asc' === ($query['sortOrder'] ?? null);

        $total = $this->stats->countActive($range->fromSql(), $range->toSql());
        $posts = $this->stats->pageActive(
            $range->fromSql(),
            $range->toSql(),
            $sortColumn,
            $ascending,
            $page->offset(),
            $page->limit
        );

        return $this->json([
            'success' => true,
            'data' => array_map(static fn (PostRecord $post): array => self::row($post), $posts),
            'pagination' => [
                'totalPosts' => $total,
                'currentPage' => $page->page,
                'totalPages' => $page->totalPages($total),
                'limit' => $page->limit,
            ],
            'dateRange' => $range->toJson(),
            'cids' => [AdminCid::LOCAL],
        ]);
    }

    /**
     * T3.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function post(WP_REST_Request $request): WP_REST_Response
    {
        $query = $request->get_query_params();
        if (!AdminCid::accepts($query['cid'] ?? null)) {
            return AdminResponse::accessDenied();
        }
        $entity = Input::objectId(Input::path($request, 'entity'));
        if (null === $entity) {
            return $this->error(400, 'Invalid entity ID');
        }
        $post = $this->posts->findByEntity($entity);
        if (null === $post) {
            return $this->error(404, 'Post not found');
        }
        $range = StatsRange::of($query['dateFrom'] ?? null, $query['dateTo'] ?? null, $this->clock->milliseconds());

        return $this->json([
            'success' => true,
            'entityId' => $entity,
            'interactionTotals' => [
                'comments' => $post->commentCount,
                'likes' => $post->likesCount,
                'shares' => $post->sharesCount,
            ],
            'postStatsByHour' => $this->hours->post($post->id, $range->fromSql(), $range->toSql()),
            'geoStats' => [],
            'dateRange' => $range->toJson(),
        ]);
    }

    /**
     * One post of T2's list (no `_id`, as the original's projection).
     *
     * @return array<string, mixed>
     */
    private static function row(PostRecord $post): array
    {
        return [
            'entity' => $post->entity,
            'title' => $post->title ?? self::UNTITLED,
            'link' => $post->link,
            'viewsCount' => $post->viewsCount,
            'likesCount' => $post->likesCount,
            'commentCount' => $post->commentCount,
            'sharesCount' => $post->sharesCount,
            'created_at' => ApiDate::fromSql($post->createdAt),
        ];
    }
}
