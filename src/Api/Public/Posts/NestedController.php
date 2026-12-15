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
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostVisibility;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /posts/{entity}/nested` (specs/public-api.md §4.3): the whole visible subtree under a comment, for deep
 * links to a reply. Errors keep the original's shape C with status 500 and its messages.
 *
 * As in the original, `entity` is only echoed (`entityId`) and `replyId` is ignored. One check is added: the
 * root's post must be active, because a trashed post's comments stop showing everywhere (decision D9).
 */
final class NestedController extends Controller
{
    /**
     * @param CommentRepository $comments The root comment.
     * @param PostRepository    $posts    The root's post.
     * @param ThreadPages       $pages    The cached guest tree.
     * @param ViewerMarks       $marks    The reader's own marks.
     * @param ProfileDecorations|null $decorations The enabled extensions' profile fields, after the cache; null for
     *                                             none.
     * @param ThreadModerators|null $moderators Who reads the moderator's view (specs/frontend-moderation.md §5);
     *                                          null for nobody.
     */
    public function __construct(
        private CommentRepository $comments,
        private PostRepository $posts,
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
                '/posts/(?P<entity>[^/]+)/nested',
                fn (ApiRequest $request): WP_REST_Response => $this->nested($request),
                auth: Route::AUTH_OPTIONAL,
                guestCache: true,
                readLimited: true
            ),
        ];
    }

    /**
     * `getNestedComments`.
     *
     * @throws DatabaseError
     */
    private function nested(ApiRequest $request): WP_REST_Response
    {
        $commentId = Input::objectId(Input::query($request->wp, 'commentId'));
        if (null === $commentId) {
            return $this->failure('Invalid comment ID');
        }
        $root = $this->comments->findById($commentId);
        $post = null === $root ? null : $this->posts->findById($root->post);
        $active = null !== $post && PostVisibility::isPublic($post);
        $moderator = null !== $this->moderators && $this->moderators->allows($request->user);
        // A removed comment with replies is a placeholder whose replies stay readable (decision D28); a moderator
        // also reads under a comment a moderator hid or one pending (specs/frontend-moderation.md §5.1).
        if (null === $root || !$active || !self::listed($root, $moderator)) {
            return $this->failure('Comment not found or not visible');
        }
        $tree = $this->pages->nested($root, ThreadSort::fromQuery(Input::query($request->wp, 'sort')), $moderator);
        $viewer = $this->marks->viewer($request->user);
        if (null !== $viewer) {
            $tree['list'] = $this->marks->comments($viewer, $tree['list']);
        }
        if (null !== $this->decorations) {
            $tree['list'] = $this->decorations->comments($tree['list']);
        }

        return $this->json(ThreadController::marked([
            'entityId' => Input::path($request->wp, 'entity'),
            'commentId' => $commentId,
            'totalReplies' => $tree['totalReplies'],
            'hasMore' => true,
            'list' => $tree['list'],
        ], $moderator));
    }

    /**
     * Whether a comment's tree may be read: it is visible, a placeholder with replies, or, for a moderator, a comment
     * a moderator hid or one pending.
     */
    private static function listed(CommentRecord $comment, bool $moderator): bool
    {
        return $comment->visible || $comment->repliesCount > 0
            || ($moderator && ($comment->hiddenByModerator() || $comment->pending()));
    }
}
