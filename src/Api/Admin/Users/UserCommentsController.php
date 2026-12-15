<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\AuthorCommentsQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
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
 * What a member wrote, for the users screen's modal (specs/admin-api.md U2 `GET /client/users/:author/stats`, U3
 * `GET /client/users/:author/comments-list`; `moderate_comments`, decision D47): every comment and reply of the
 * member on the site's posts, visible or not (AuthorCommentsQuery).
 *
 * - `cid` follows §0.3 on both: a missing one names the site (the original answered 400 `CID required`); another
 *   site's answers 403 `Access denied`.
 * - U2 counts the comments, the likes and the replies they received, and the comments per UTC day, oldest day first.
 *   `dateFrom` and `dateTo` limit it to the comments created between them (inclusive) only when both are dates. It
 *   does not look the profile up, as the original did not: an unknown author has no comments. `stats._id` is null
 *   when there is at least one comment and absent otherwise, the original's aggregation artifact.
 * - U3 answers 404 `Profile not found` for an unknown author, then a page of the comments, newest first, optionally
 *   only those whose text contains `search` (ignoring case), each as stored (CommentDocument) with its post.
 */
final class UserCommentsController extends AdminController
{
    /**
     * @param AuthorCommentsQuery $comments A member's comments.
     * @param ProfileRepository   $profiles Profiles.
     * @param PostRepository      $posts    The comments' posts.
     */
    public function __construct(
        private AuthorCommentsQuery $comments,
        private ProfileRepository $profiles,
        private PostRepository $posts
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
                '/client/users/(?P<author>[^/]+)/stats',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->stats($request),
                cloud: CloudPolicy::U2
            ),
            new AdminRoute(
                'GET',
                '/client/users/(?P<author>[^/]+)/comments-list',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::U3
            ),
        ];
    }

    /**
     * U2.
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
        $from = ApiDate::toSql($query['dateFrom'] ?? null);
        $to = ApiDate::toSql($query['dateTo'] ?? null);
        $stats = $this->comments->stats(
            Input::path($request, 'author'),
            null === $to ? null : $from,
            null === $from ? null : $to
        );

        return $this->json([
            'success' => true,
            'data' => [
                'stats' => (0 === $stats['comments'] ? [] : ['_id' => null]) + [
                    'totalComments' => $stats['comments'],
                    'totalLikesReceived' => $stats['likes'],
                    'totalRepliesReceived' => $stats['replies'],
                    'chartData' => array_map(
                        static fn (array $day): array => ['count' => $day['count'], 'date' => $day['date']],
                        $stats['days']
                    ),
                ],
            ],
        ]);
    }

    /**
     * U3.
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
        $author = Input::path($request, 'author');
        if ('' === $author || null === $this->profiles->findByAuthor($author)) {
            return $this->error(404, 'Profile not found');
        }
        $page = ListPage::of($query);
        $search = is_string($query['search'] ?? null) ? $query['search'] : '';

        $total = $this->comments->count($author, $search);
        $comments = $this->comments->page($author, $search, $page->offset(), $page->limit);
        $posts = [];
        $postIds = array_values(array_unique(array_map(static fn (CommentRecord $c): string => $c->post, $comments)));
        foreach ($this->posts->findByIds($postIds) as $post) {
            $posts[$post->id] = $post;
        }

        return $this->json([
            'success' => true,
            'data' => [
                'comments' => array_map(
                    static fn (CommentRecord $comment): array => CommentDocument::of(
                        $comment,
                        $posts[$comment->post] ?? null
                    ),
                    $comments
                ),
                'pagination' => $page->counts($total),
            ],
        ]);
    }
}
