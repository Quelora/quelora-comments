<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\PostCommentsQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Admin\ListPage;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Settings\ConfigTree;
use Quelora\Comments\Infrastructure\Settings\Post\EffectivePostConfig;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The comments of one post for moderators (specs/admin-api.md P6 `GET /client/posts/:postId/`, `moderate_comments`,
 * decision D47): a page of its visible top-level comments, newest first, each with its two newest visible replies,
 * and a summary of the post's comment settings.
 *
 * - The post is named by its `_id` (the posts list and the reports link with it) and must be active: a post in the
 *   trash shows no comments anywhere (decision D9).
 * - Hidden and deleted comments are not listed, as in the original: hiding one in this view removes it from it.
 * - `search` is a plain substring of the text, `author` an exact author id, `lastCommentId` an optional cursor that
 *   is ignored when it is not an id.
 * - `postConfig` reads the post's effective configuration (decision D71), so `visibility` is always present.
 */
final class PostCommentsController extends AdminController
{
    /** Replies listed under each comment. */
    private const REPLIES = 2;

    /**
     * @param PostRepository      $posts    Quelora posts.
     * @param PostCommentsQuery   $query    The post's top-level comments.
     * @param CommentRepository   $comments Their replies.
     * @param ProfileRepository   $profiles The authors.
     * @param SitePostConfigStore $defaults The site's post defaults.
     */
    public function __construct(
        private PostRepository $posts,
        private PostCommentsQuery $query,
        private CommentRepository $comments,
        private ProfileRepository $profiles,
        private SitePostConfigStore $defaults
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
                '/client/posts/(?P<postId>[^/]+)/?',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->list($request),
                cloud: CloudPolicy::P6
            ),
        ];
    }

    /**
     * P6.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function list(WP_REST_Request $request): WP_REST_Response
    {
        $postId = Input::objectId(Input::path($request, 'postId'));
        if (null === $postId) {
            return $this->error(400, 'Invalid post ID format');
        }
        $post = $this->posts->findById($postId);
        if (null === $post || PostRecord::STATUS_ACTIVE !== $post->deletionStatus) {
            return $this->error(404, 'Post not found');
        }

        $query = $request->get_query_params();
        $page = ListPage::of($query);
        $search = Input::text($query['search'] ?? null) ?? '';
        $author = Input::text($query['author'] ?? null) ?? '';
        $before = Input::cursor($query['lastCommentId'] ?? null);
        $total = $this->query->count($post->id, $search, $author, $before);
        $comments = $this->query->page($post->id, $search, $author, $before, $page->offset(), $page->limit);

        $replies = [];
        foreach ($comments as $comment) {
            if ($comment->repliesCount > 0) {
                $replies[$comment->id] = $this->comments->pageReplies($comment->id, null, true, self::REPLIES);
            }
        }
        $profiles = $this->profiles->findByIds(array_map(
            static fn (CommentRecord $comment): string => $comment->profileId,
            array_merge($comments, ...array_values($replies))
        ));
        $format = static fn (CommentRecord $comment): array => ModeratedComment::format(
            $comment,
            $profiles[$comment->profileId] ?? null
        );

        $listed = [];
        foreach ($comments as $comment) {
            $item = $format($comment);
            if ([] !== ($replies[$comment->id] ?? [])) {
                $item['replies'] = array_map($format, $replies[$comment->id]);
            }
            $listed[] = $item;
        }
        $last = end($comments);

        return $this->json([
            'success' => true,
            'data' => [
                'comments' => $listed,
                'postConfig' => $this->summary($post),
                'pagination' => $page->pagination($total) + [
                    'lastCommentId' => false === $last ? null : $last->id,
                ],
            ],
        ]);
    }

    /**
     * The post's comment settings the view shows as chips.
     *
     * @return array<string, mixed>
     */
    private function summary(PostRecord $post): array
    {
        $config = EffectivePostConfig::resolve($this->defaults->current(), $post->config);
        $words = ConfigTree::get($config, ['moderation', 'banned_words']);

        return [
            'allowComments' => (bool) ConfigTree::get($config, ['interaction', 'allow_comments']),
            'toxicityFilter' => (bool) ConfigTree::get($config, ['moderation', 'enable_toxicity_filter']),
            'description' => $post->description ?? '',
            'visibility' => (string) ConfigTree::get($config, ['visibility']),
            'banned_words' => is_array($words) ? array_values($words) : [],
            'enable_content_moderation' => (bool) ConfigTree::get(
                $config,
                ['moderation', 'enable_content_moderation']
            ),
            'moderation_prompt' => (string) ConfigTree::get($config, ['moderation', 'moderation_prompt']),
        ];
    }
}
