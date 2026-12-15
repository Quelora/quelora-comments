<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Moderation;

use Quelora\Comments\Api\Admin\Posts\ModeratedComment;
use Quelora\Comments\Domain\Moderation\CommentModeration;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Audio\AudioRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\DeletedByAuthor;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\NotPending;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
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
 * Comments held for approval in the admin app (plan specs/audio-comments.md §8.2): M7 approves one, M8 lists the
 * queue, M9 serves a recording whatever its comment's state, so a moderator hears it next to the text. Every audio
 * comment is held for a human (stage 11.3), and only audio comments are held, so the queue is the recordings whose
 * comments still wait. Rejecting is M3 on the pending comment.
 *
 * The local controller answers in both modes (CloudPolicy::LOCAL): the recordings never leave the site, and in cloud
 * mode, where the cloud's settings turn audio comments off, the local queue only holds what was held before the
 * switch.
 */
final class HeldCommentsController extends AdminController
{
    /** Comments a page of M8. */
    public const PAGE = 20;

    /**
     * @param CommentRepository $comments   Comments.
     * @param PostRepository    $posts      Their posts.
     * @param ProfileRepository $profiles   Their authors.
     * @param AudioRepository   $audios     The recordings.
     * @param CommentModeration $moderation Approval.
     */
    public function __construct(
        private CommentRepository $comments,
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private AudioRepository $audios,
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
                '/client/comments/(?P<commentId>[^/]+)/approve',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->approve($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'GET',
                '/client/comments/pending',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->pending($request),
                cloud: CloudPolicy::LOCAL
            ),
            new AdminRoute(
                'GET',
                '/client/comments/(?P<commentId>[^/]+)/audio',
                AdminCapability::CONTENT,
                /** @param WP_REST_Request<array<string, mixed>> $request */
                fn (WP_REST_Request $request): WP_REST_Response => $this->audio($request),
                cloud: CloudPolicy::LOCAL
            ),
        ];
    }

    /**
     * M7: the comment is published as if it had just been posted (§6.2).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function approve(WP_REST_Request $request): WP_REST_Response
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
        if ($comment->visible) {
            return $this->error(409, 'Comment is not pending approval');
        }
        try {
            $this->moderation->approve($comment);
        } catch (RowNotFound) {
            return $this->error(404, 'Comment/Post not found');
        } catch (DeletedByAuthor) {
            return $this->error(409, 'Comment deleted by its author');
        } catch (NotPending) {
            return $this->error(409, 'Comment is not pending approval');
        }

        return $this->json(['success' => true, 'message' => 'Comment approved']);
    }

    /**
     * M8: the queue, oldest first, with each comment's post.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function pending(WP_REST_Request $request): WP_REST_Response
    {
        $after = Input::cursor($request->get_query_params()['lastCommentId'] ?? null);
        $ids = $this->audios->pendingCommentIds($after, self::PAGE + 1);
        $hasMore = count($ids) > self::PAGE;
        $listed = [];
        foreach (array_slice($ids, 0, self::PAGE) as $id) {
            $comment = $this->comments->findById($id);
            if (null === $comment) {
                continue;
            }
            $post = $this->posts->findById($comment->post);
            $profile = $this->profiles->findById($comment->profileId);
            $listed[] = ModeratedComment::format($comment, $profile) + [
                'post' => null === $post ? null : [
                    '_id' => $post->id,
                    'title' => $post->title,
                    'entity' => $post->entity,
                    'link' => $post->link,
                ],
            ];
        }

        return $this->json(['comments' => $listed, 'hasMore' => $hasMore]);
    }

    /**
     * M9: the recording of any comment of the site, held, hidden or visible.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     * @throws DatabaseError
     */
    private function audio(WP_REST_Request $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request, 'commentId'));
        if (null === $id) {
            return $this->error(400, 'Invalid comment ID.');
        }
        $comment = $this->comments->findById($id);
        if (null === $comment || $comment->deletedByAuthor()) {
            return $this->error(404, 'Comment not found or not visible.');
        }
        if (!$comment->hasAudio) {
            return $this->error(404, 'This comment does not have an audio.');
        }
        $recording = $this->audios->find($comment->id);
        if (null === $recording) {
            return $this->error(404, 'Audio not found for this comment.');
        }

        return $this->json(['audio' => $recording->audioData, 'commentId' => $comment->id]);
    }
}
