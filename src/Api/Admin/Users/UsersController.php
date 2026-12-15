<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileListQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminResponse;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The users list (specs/admin-api.md U1 `GET /client/users`; `moderate_comments`, decision D47): the profiles of the
 * site's WordPress users (decision D2; ProfileListQuery) in the projection the ban routes answer too (ProfileRow,
 * decision D8), with a search on the names, a sort and pages.
 *
 * - `cid` follows §0.3: a missing one names the site (the original answered 400 `Client ID is required`); another
 *   site's answers 403 `Access denied`.
 * - `search` matches a substring of `name`, `given_name` or `family_name`, ignoring case (the original's
 *   case-insensitive regular expression).
 * - `sort` is a stored field of the projection (ProfileListQuery::SORT_COLUMNS; the screen sends `created_at`,
 *   `name`, `commentsCount` or `likesCount`); another value sorts by `created_at`, the default. `order` `desc` (the
 *   default) sorts descending, anything else ascending, as the original; ties are broken by `_id`, descending.
 */
final class UsersController extends AdminController
{
    /**
     * @param ProfileListQuery $profiles The profiles list.
     */
    public function __construct(private ProfileListQuery $profiles)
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
                '/client/users',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::U1
            ),
        ];
    }

    /**
     * U1.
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
        $page = ListPage::of($query);
        $search = is_string($query['search'] ?? null) ? $query['search'] : '';
        $sort = $query['sort'] ?? null;
        $column = is_string($sort) && in_array($sort, ProfileListQuery::SORT_COLUMNS, true) ? $sort : 'created_at';
        $ascending = 'desc' !== ($query['order'] ?? 'desc');

        $total = $this->profiles->count($search);
        $users = $this->profiles->page($search, $column, $ascending, $page->offset(), $page->limit);

        return $this->json([
            'success' => true,
            'data' => [
                'users' => array_map(static fn (ProfileRecord $profile): array => ProfileRow::of($profile), $users),
                'pagination' => $page->pagination($total),
            ],
        ]);
    }
}
