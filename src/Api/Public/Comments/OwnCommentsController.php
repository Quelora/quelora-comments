<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Domain\Comments\CommentPipeline;
use Quelora\Comments\Domain\Comments\CommentSender;
use Quelora\Comments\Domain\Comments\CommentWrites;
use Quelora\Comments\Domain\Comments\Refusal;
use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Extensions\ProfileDecorations;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `PATCH /comments/{entity}/comment/{comment}/edit` and `DELETE /comments/{entity}/comment/{comment}/delete`
 * (specs/public-api.md §5.3, §5.4): the author's own visible comment. The `entity` of the path is ignored, as in the
 * original; the comment's stored post decides.
 *
 * An edit runs the pipeline before its gates, as the original did, but is never refused for a closed post: decision
 * D30 closes the post to new comments only. A delete is not refused for a ban (decision D27 stops new writes, and
 * removing one's own words is not one).
 *
 * An edit creates no row but runs the moderation and language checks again, which may ask their providers: without
 * a persistent object cache every edit is counted in the rate events table (decision D88).
 */
final class OwnCommentsController extends Controller
{
    /**
     * Edit window in minutes when the post sets none, or sets 0 (`edit_time_limit || 5`).
     */
    private const EDIT_MINUTES = 5;

    /**
     * @param Suspensions       $suspensions The ban check.
     * @param CommentPipeline   $pipeline    The text checks.
     * @param CommentRepository $comments    The comment.
     * @param PostRepository    $posts       The comment's post, whatever its status.
     * @param ProfileRepository $profiles    The author's profile for the answer.
     * @param PostTargets       $targets     The post's rules.
     * @param CommentWrites     $writes      The writes.
     * @param Clock             $clock       "Now", for the edit window.
     * @param ProfileDecorations|null $decorations The enabled extensions' profile fields; null for none.
     */
    public function __construct(
        private Suspensions $suspensions,
        private CommentPipeline $pipeline,
        private CommentRepository $comments,
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private PostTargets $targets,
        private CommentWrites $writes,
        private Clock $clock,
        private ?ProfileDecorations $decorations = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'PATCH',
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/edit',
                fn (ApiRequest $request): WP_REST_Response => $this->edit($request),
                auth: Route::AUTH_REQUIRED,
                rateEvents: true
            ),
            new Route(
                'DELETE',
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/delete',
                fn (ApiRequest $request): WP_REST_Response => $this->delete($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `editComment`.
     *
     * @throws DatabaseError
     * @throws RowNotFound
     */
    private function edit(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $raw = Input::path($request->wp, 'comment');
        $id = Input::objectId($raw);
        if (null === $id) {
            // The original did not validate the id: MongoDB's cast error reached the client.
            return $this->message(500, sprintf(
                'Cast to ObjectId failed for value "%s" (type string) at path "_id" for model "Comment"',
                $raw
            ));
        }
        $comment = $this->own($id, $user);
        if (null === $comment) {
            return $this->message(404, 'Comment not found or not authorized');
        }
        if ($comment->hasAudio) {
            return $this->message(403, 'Comments with audio cannot be edited');
        }
        // The edit's permission and time limit are checked before toxicity and moderation, which cost a provider
        // request; the original checked them after the whole pipeline (specs/services.md §6.3, "Order defect"). The
        // editor is the comment's author, so the disallowed keys see the author and where the edit comes from.
        $draft = $this->pipeline->check(
            Input::body($request->wp)['text'] ?? null,
            $comment->entity,
            null !== $comment->parent,
            new CommentSender(
                $user->userId,
                $request->ip,
                (string) $request->wp->get_header('user_agent'),
                (string) $request->wp->get_header('referer')
            ),
            false,
            fn (array $config): ?Refusal => $this->editRefusal($comment, $config)
        );
        if ($draft instanceof Refusal) {
            return $this->message($draft->status, $draft->message);
        }
        $profile = $this->profiles->findById($comment->profileId);
        if (null === $profile) {
            return $this->failure('Profile not found');
        }

        $written = WrittenComment::format($this->writes->edit($comment, $draft), $profile, true);

        return $this->json([
            'message' => 'Comment updated successfully',
            'comment' => null === $this->decorations ? $written : $this->decorations->comment($written),
        ]);
    }

    /**
     * Why the post refuses the edit of a comment, or null: edits turned off, or the edit time limit passed.
     *
     * @param array<string, mixed> $config The post's effective configuration.
     */
    private function editRefusal(CommentRecord $comment, array $config): ?Refusal
    {
        $editing = $config['editing'] ?? [];
        $editing = is_array($editing) ? $editing : [];
        if (false === ($editing['allow_edits'] ?? null)) {
            return new Refusal(403, 'Editing comments is not allowed for this post.');
        }
        $age = $this->clock->milliseconds() - SqlDateTime::toMilliseconds($comment->createdAt);
        if ($age > self::minutes($editing['edit_time_limit'] ?? null) * 60_000) {
            return new Refusal(403, 'The time to edit this comment has expired.');
        }

        return null;
    }

    /**
     * `deleteComment`.
     *
     * @throws DatabaseError
     * @throws RowNotFound
     */
    private function delete(ApiRequest $request): WP_REST_Response
    {
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $id) {
            return $this->message(400, 'Invalid comment ID');
        }
        $comment = $this->own($id, $request->requireUser());
        if (null === $comment) {
            return $this->message(404, 'Comment not found or not authorized');
        }
        $post = $this->posts->findById($comment->post);
        if (null === $post) {
            return $this->message(404, 'Post not found.');
        }
        $editing = $this->targets->config($post)['editing'] ?? [];
        if (is_array($editing) && false === ($editing['allow_delete'] ?? null)) {
            return $this->message(403, 'Deleting comments is not allowed for this post.');
        }
        $this->writes->delete($comment);

        return $this->json([
            'message' => 'Comment deleted successfully',
            'commentId' => $comment->id,
            'entityId' => $comment->entity,
        ]);
    }

    /**
     * The user's visible comment (`{_id, author, visible: true}`), or null.
     *
     * @throws DatabaseError
     */
    private function own(string $id, AuthenticatedUser $user): ?CommentRecord
    {
        $comment = $this->comments->findById($id);

        return null !== $comment && $comment->visible && $comment->author === $user->author ? $comment : null;
    }

    /**
     * The edit window as JavaScript's `limit || 5` reads it: a positive number counts, anything else is 5.
     */
    private static function minutes(mixed $value): float
    {
        return (is_int($value) || is_float($value)) && $value > 0 ? (float) $value : self::EDIT_MINUTES;
    }
}
