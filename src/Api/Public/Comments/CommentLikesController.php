<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use JsonException;
use Quelora\Comments\Api\Public\Posts\ViewerMarks;
use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Reactions\CommentLikes;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `PUT /comments/{entity}/comment/{comment}/like` and `GET /comments/likes/{entity}` with `commentIds`
 * (specs/public-api.md §5.5, §5.9). Without `commentIds` the second route lists who liked the comment whose id is
 * the path's `entity`, as the original did (Q18); CommentLikersController answers that.
 *
 * The like creates the caller's profile on first interaction, as §5.5 recommends, where the original failed with
 * "Profile not found". A banned profile cannot like (decision D27).
 */
final class CommentLikesController extends Controller
{
    /**
     * Ids read per batch request: the original had no limit, §5.9 recommends one.
     */
    private const MAX_IDS = 200;

    /**
     * Ids per database query (CommentRepository::findByIds).
     */
    private const CHUNK = 100;

    /**
     * @param Suspensions             $suspensions The ban check.
     * @param PostTargets             $targets     The post and its rules.
     * @param CommentRepository       $comments    The liked comment.
     * @param Actors                  $actors      The caller's profile.
     * @param CommentLikes            $likes       The toggle.
     * @param ViewerMarks             $marks       The caller's existing profile.
     * @param LikeRepository          $likeRows    Which comments the caller likes.
     * @param CommentLikersController $likers      The list branch of the batch route.
     */
    public function __construct(
        private Suspensions $suspensions,
        private PostTargets $targets,
        private CommentRepository $comments,
        private Actors $actors,
        private CommentLikes $likes,
        private ViewerMarks $marks,
        private LikeRepository $likeRows,
        private CommentLikersController $likers
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'PUT',
                '/comments/(?P<entity>[^/]+)/comment/(?P<comment>[^/]+)/like',
                fn (ApiRequest $request): WP_REST_Response => $this->toggle($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'GET',
                '/comments/likes/(?P<entity>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->batch($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `likeComment`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function toggle(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $suspended = $this->suspensions->refusal($user);
        if (null !== $suspended) {
            return $suspended;
        }
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        $id = Input::objectId(Input::path($request->wp, 'comment'));
        if (null === $entity || null === $id) {
            return $this->error(400, 'Invalid entity or comment ID');
        }
        $post = $this->targets->forWrite($entity);
        if (null === $post) {
            return $this->message(404, 'Post not found');
        }
        if (!$this->targets->allows($post, 'allow_likes')) {
            return $this->message(403, 'Likes are not allowed.');
        }
        $comment = $this->comments->findById($id);
        if (null === $comment || !$comment->visible || $comment->post !== $post->id) {
            return $this->message(404, 'Comment not found or not visible');
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->failure('Profile not found');
        }
        $toggle = $this->likes->toggle($comment, $profile);

        return $this->json([
            'liked' => $toggle->liked,
            'likesCount' => $toggle->likesCount ?? $comment->likesCount,
            'message' => $toggle->liked ? 'Like added on the comment :-)' : 'Like removed on the comment :-)',
        ]);
    }

    /**
     * `getLikes`, `commentIds` branch: the like state of the listed comments, as a bare array in request order.
     *
     * @throws DatabaseError
     */
    private function batch(ApiRequest $request): WP_REST_Response
    {
        $raw = Input::query($request->wp, 'commentIds');
        if (null === $raw) {
            return $this->likers->likers($request, Input::path($request->wp, 'entity'));
        }
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->message(400, 'Invalid commentIds format');
        }
        if (!is_array($decoded)) {
            // `ids.filter(...)` on what JSON.parse returned.
            return $this->failure(
                null === $decoded ? "Cannot read properties of null (reading 'filter')" : 'ids.filter is not a function'
            );
        }
        $requested = [];
        foreach ($decoded as $value) {
            $id = Input::objectId($value);
            if (null !== $id) {
                $requested[] = $id;
            }
        }
        $requested = array_slice($requested, 0, self::MAX_IDS);
        if ([] === $requested) {
            return $this->json([]);
        }

        return $this->json($this->states($requested, $request));
    }

    /**
     * `{commentId, likesCount, authorLiked}` per requested id; unknown ids count 0 likes.
     *
     * @param list<string> $ids Valid ids, in request order.
     * @return list<array{commentId: string, likesCount: int, authorLiked: bool}>
     * @throws DatabaseError
     */
    private function states(array $ids, ApiRequest $request): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            $found += $this->comments->findByIds($chunk);
        }
        $viewer = $this->marks->viewer($request->user);
        $liked = null === $viewer
            ? []
            : array_fill_keys($this->likeRows->likedTargetIds($viewer->id, LikeRecord::TYPE_COMMENT, $ids), true);

        return array_map(static fn (string $id): array => [
            'commentId' => $id,
            'likesCount' => isset($found[$id]) ? $found[$id]->likesCount : 0,
            'authorLiked' => isset($liked[$id]),
        ], $ids);
    }
}
