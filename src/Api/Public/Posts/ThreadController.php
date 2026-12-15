<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Quelora\Comments\Domain\Moderation\ThreadModerators;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadSort;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /posts/{entity}/thread` and `GET /posts/{entity}/replies/{commentId}` (specs/public-api.md §4.1, §4.2):
 * keyset pages of a post's comments and of a comment's replies. Reads never create posts: an entity without an
 * active post is "not found" (decisions D73, D9).
 */
final class ThreadController extends Controller
{
    /**
     * @param PostRepository    $posts    Posts by entity.
     * @param CommentRepository $comments The parent of a replies page.
     * @param ThreadPages       $pages    The cached guest bodies.
     * @param ViewerMarks       $marks    The reader's own marks.
     * @param ProfileDecorations|null $decorations The enabled extensions' profile fields, after the cache; null for
     *                                             none.
     * @param ThreadModerators|null $moderators Who reads the moderator's view (specs/frontend-moderation.md §5);
     *                                          null for nobody.
     */
    public function __construct(
        private PostRepository $posts,
        private CommentRepository $comments,
        private ThreadPages $pages,
        private ViewerMarks $marks,
        private ?ProfileDecorations $decorations = null,
        private ?ThreadModerators $moderators = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'GET',
                '/posts/(?P<entity>[^/]+)/thread',
                fn (ApiRequest $request): WP_REST_Response => $this->thread($request),
                auth: Route::AUTH_OPTIONAL,
                guestCache: true,
                readLimited: true
            ),
            new Route(
                'GET',
                '/posts/(?P<entity>[^/]+)/replies/(?P<commentId>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->replies($request),
                auth: Route::AUTH_OPTIONAL,
                guestCache: true,
                readLimited: true
            ),
        ];
    }

    /**
     * `getEntityThread`. For a signed-in reader the post-level `authorLiked`/`authorBookmarked` keys are added only
     * when true, as the original's sidecar did.
     *
     * @throws DatabaseError
     */
    private function thread(ApiRequest $request): WP_REST_Response
    {
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            return $this->message(400, 'Invalid entity ID.');
        }
        $post = $this->posts->findActiveByEntity($entity);
        if (null === $post) {
            return $this->message(404, 'Post not found.');
        }
        $moderator = $this->moderator($request);
        $body = $this->pages->thread(
            $post,
            ThreadSort::fromQuery(Input::query($request->wp, 'sort')),
            Input::cursor(Input::query($request->wp, 'lastCommentId')),
            Input::flag(Input::query($request->wp, 'includeLast')),
            $moderator
        );
        $viewer = $this->marks->viewer($request->user);
        if (null !== $viewer) {
            $body['comments']['list'] = $this->marks->comments($viewer, $body['comments']['list']);
            $marks = $this->marks->post($viewer, $post->id);
            if ($marks['liked']) {
                $body['authorLiked'] = true;
            }
            if ($marks['bookmarked']) {
                $body['authorBookmarked'] = true;
            }
        }
        if (null !== $this->decorations) {
            $body['comments']['list'] = $this->decorations->comments($body['comments']['list']);
        }

        return $this->json(self::marked($body, $moderator));
    }

    /**
     * `getEntityReplies`: the direct replies of a visible comment of the post.
     *
     * @throws DatabaseError
     */
    private function replies(ApiRequest $request): WP_REST_Response
    {
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        $commentId = Input::objectId(Input::path($request->wp, 'commentId'));
        if (null === $entity || null === $commentId) {
            return $this->message(400, 'Invalid entity or comment ID.');
        }
        $post = $this->posts->findActiveByEntity($entity);
        if (null === $post) {
            return $this->message(404, 'Post not found.');
        }
        $parent = $this->comments->findById($commentId);
        $moderator = $this->moderator($request);
        // A removed comment with replies is a placeholder whose replies stay readable (decision D28); a moderator
        // also reads under a comment a moderator hid or one pending (specs/frontend-moderation.md §5.1).
        if (null === $parent || !self::listed($parent, $moderator) || $parent->post !== $post->id) {
            return $this->message(404, 'Comment not found.');
        }
        $body = $this->pages->replies(
            $post,
            $parent,
            ThreadSort::fromQuery(Input::query($request->wp, 'sort')),
            Input::cursor(Input::query($request->wp, 'lastCommentId')),
            Input::flag(Input::query($request->wp, 'includeLast')),
            $moderator
        );
        $viewer = $this->marks->viewer($request->user);
        if (null !== $viewer) {
            $body['comments']['list'] = $this->marks->comments($viewer, $body['comments']['list']);
        }
        if (null !== $this->decorations) {
            $body['comments']['list'] = $this->decorations->comments($body['comments']['list']);
        }

        return $this->json(self::marked($body, $moderator));
    }

    /**
     * Whether the reader gets the moderator's view (specs/frontend-moderation.md §5).
     *
     * @throws DatabaseError
     */
    private function moderator(ApiRequest $request): bool
    {
        return null !== $this->moderators && $this->moderators->allows($request->user);
    }

    /**
     * Whether a comment's replies may be listed: it is visible, a placeholder with replies, or, for a moderator, a
     * comment a moderator hid or one pending.
     */
    private static function listed(CommentRecord $comment, bool $moderator): bool
    {
        return $comment->visible || $comment->repliesCount > 0
            || ($moderator && ($comment->hiddenByModerator() || $comment->pending()));
    }

    /**
     * The body with `moderator: true` for a moderator, the only sign the widget gets of it (§5.2).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function marked(array $body, bool $moderator): array
    {
        return $moderator ? $body + ['moderator' => true] : $body;
    }
}
