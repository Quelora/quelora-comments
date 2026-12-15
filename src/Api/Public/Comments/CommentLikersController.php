<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Comments;

use Quelora\Comments\Api\Public\Posts\ViewerMarks;
use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostVisibility;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /comments/likes/{entity}/comments/{commentId}` (specs/public-api.md §5.10): who liked a comment, newest like
 * first, whatever the comment's visibility, as in the original. Items are the like-list items of §4.0 without
 * `locale`. A comment of a post that is not public (trashed, draft, private or password-protected) is not found: the
 * original listed its likers too, which would name the readers of a post the thread routes do not show.
 *
 * The list is the same for every reader and is cached under the post's version, which every like bumps; the reader's
 * follow flags are added after it for a reader with a profile (decision D89; all false while following is switched
 * off).
 */
final class CommentLikersController extends Controller
{
    /**
     * Likes read per request (`getLikes`).
     */
    private const LIMIT = 100;

    /**
     * Seconds a cached list lives at most; a like invalidates it earlier.
     */
    private const TTL = 60;

    /**
     * @param CommentRepository $comments  The comment.
     * @param PostRepository    $posts     The comment's post, which must be public.
     * @param LikeRepository    $likes     Its likes.
     * @param ProfileRepository $profiles  The likers.
     * @param ViewerMarks       $marks     The reader's profile.
     * @param CacheService      $cache     Versioned cache.
     * @param Clock             $clock     "Now", the original's fallback for a missing creation date.
     * @param FollowRelations   $relations The reader's follow flags.
     */
    public function __construct(
        private CommentRepository $comments,
        private PostRepository $posts,
        private LikeRepository $likes,
        private ProfileRepository $profiles,
        private ViewerMarks $marks,
        private CacheService $cache,
        private Clock $clock,
        private FollowRelations $relations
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
                '/comments/likes/(?P<entity>[^/]+)/comments/(?P<commentId>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->likers(
                    $request,
                    Input::path($request->wp, 'commentId')
                ),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `getLikes`, list branch, for the comment id `$target` as the request gave it.
     *
     * @throws DatabaseError
     */
    public function likers(ApiRequest $request, string $target): WP_REST_Response
    {
        $request->requireUser();
        $id = Input::objectId($target);
        if (null === $id) {
            return $this->message(400, 'Invalid comment ID.');
        }
        $comment = $this->comments->findById($id);
        $post = null === $comment ? null : $this->posts->findById($comment->post);
        if (null === $comment || null === $post || !PostVisibility::isPublic($post)) {
            return $this->message(404, 'Comment not found.');
        }
        $likers = $this->cache->remember(
            'comment-likers:' . $comment->id,
            [CacheService::post($comment->post)],
            self::TTL,
            fn (): array => $this->list($comment)
        );
        $viewer = $this->marks->viewer($request->user);
        if (null !== $viewer) {
            $likers = $this->relations->appendFlags($likers, $viewer, 'profileId');
        }

        return $this->json([
            'commentId' => $comment->id,
            'totalLikes' => $comment->likesCount,
            'displayedLikes' => count($likers),
            'likes' => $likers,
        ]);
    }

    /**
     * The like-list items of the comment's latest likes, with the original's defaults for missing fields.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function list(CommentRecord $comment): array
    {
        $likes = $this->likes->pageByTarget(LikeRecord::TYPE_COMMENT, $comment->id, null, self::LIMIT);
        $profiles = $this->profiles->findByIds(
            array_map(static fn (LikeRecord $like): string => $like->profileId, $likes)
        );
        $items = [];
        foreach ($likes as $like) {
            $profile = $profiles[$like->profileId] ?? null;
            if (null === $profile) {
                continue;
            }
            $items[] = [
                'profileId' => $profile->id,
                'author' => $profile->author,
                'name' => '' !== $profile->name ? $profile->name : 'Unknown',
                'given_name' => $profile->givenName ?? 'Unknown',
                'family_name' => $profile->familyName ?? 'Unknown',
                'picture' => $profile->picture ?? '',
                'created_at' => '' !== $profile->createdAt
                    ? ApiDate::fromSql($profile->createdAt)
                    : ApiDate::fromMilliseconds($this->clock->milliseconds()),
            ];
        }

        return $items;
    }
}
