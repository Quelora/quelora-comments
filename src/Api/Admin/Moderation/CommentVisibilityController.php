<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Moderation;

use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\DeletedByAuthor;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\PendingApproval;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCapability;
use Quelora\Comments\Infrastructure\Http\Admin\AdminCid;
use Quelora\Comments\Infrastructure\Http\Admin\AdminController;
use Quelora\Comments\Infrastructure\Http\Admin\AdminRoute;
use Quelora\Comments\Infrastructure\Http\Admin\CloudPolicy;
use Quelora\Comments\Infrastructure\Http\Input;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A moderator hides a comment or shows it again (specs/admin-api.md M3 `PATCH /client/comments/:commentId/hide`, M4
 * `.../unhide`; `moderate_comments`, decision D47). The reports screen and the post comments view (decision D51) use
 * them; CommentModeration applies the rules the public API applies to a removed comment.
 *
 * Checks, in the original's order where they remain: the id (400 `Invalid ID`), the `cid` (§0.3: a missing one
 * names the site, where the original answered 400 `CID required`; another site's answers 403 `CID mismatch`, as the
 * original did for a comment of another tenant), then the comment and its post (404 `Comment/Post not found`).
 *
 * M4 only undoes a moderator's hide (decision D77): for a comment its author deleted, or one whose origin is unknown
 * (removed before the origin was recorded), it answers 409 `Comment deleted by its author` and changes nothing. The
 * original restored any invisible comment. For a comment pending approval (specs/frontend-moderation.md §4) it answers
 * 409 `Comment is pending approval`: approving it is a separate action. M3 on a pending comment rejects it.
 */
final class CommentVisibilityController extends AdminController
{
    /**
     * @param CommentRepository $comments   Comments.
     * @param PostRepository    $posts      Their posts.
     * @param CommentModeration $moderation Hide and unhide.
     */
    public function __construct(
        private CommentRepository $comments,
        private PostRepository $posts,
        private CommentModeration $moderation
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new AdminRoute(
                'PATCH',
                '/client/comments/(?P<commentId>[^/]+)/hide',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->change($request, false),
                cloud: CloudPolicy::M3
            ),
            new AdminRoute(
                'PATCH',
                '/client/comments/(?P<commentId>[^/]+)/unhide',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->change($request, true),
                cloud: CloudPolicy::M4
            ),
        ];
    }

    /**
     * M3 (`$visible` false) and M4.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function change(WP_REST_Request $request, bool $visible): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'commentId'));
        if (null === $id) {
            return $this->error(400, 'Invalid ID');
        }
        if (!AdminCid::accepts($request->get_query_params()['cid'] ?? null)) {
            return $this->error(403, 'CID mismatch');
        }
        $comment = $this->comments->findById($id);
        if (null === $comment || null === $this->posts->findById($comment->post)) {
            return $this->error(404, 'Comment/Post not found');
        }
        try {
            $visible ? $this->moderation->unhide($comment) : $this->moderation->hide($comment);
        } catch (RowNotFound) {
            // Removed between the read and the write.
            return $this->error(404, 'Comment/Post not found');
        } catch (DeletedByAuthor) {
            return $this->error(409, 'Comment deleted by its author');
        } catch (PendingApproval) {
            return $this->error(409, 'Comment is pending approval');
        }

        return $this->json(['success' => true, 'message' => $visible ? 'Comment restored' : 'Comment hidden']);
    }
}
