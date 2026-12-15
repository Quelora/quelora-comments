<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Quelora\Comments\Domain\Follows\FollowRelations;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `GET /posts/likes/{entity}` (specs/public-api.md §4.5): who liked a post, newest like first. The original's limit
 * of 100 likes applies before likes of missing profiles are dropped, so fewer may be listed.
 *
 * The list is the same for every reader and is cached under the post's version; the reader's follow flags are added
 * after it for a reader with a profile (decision D89; all false while following is switched off).
 */
final class LikersController extends Controller
{
    /**
     * Likes read per request (`getPostLikes`).
     */
    private const LIMIT = 100;

    /**
     * @param PostRepository    $posts     Posts by entity.
     * @param LikeRepository    $likes     The post's likes.
     * @param ProfileRepository $profiles  The likers.
     * @param ViewerMarks       $marks     The reader's profile.
     * @param CacheService      $cache     Versioned cache.
     * @param Clock             $clock     "Now", the original's fallback for a missing creation date.
     * @param FollowRelations   $relations The reader's follow flags.
     */
    public function __construct(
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
                '/posts/likes/(?P<entity>[^/]+)',
                fn (ApiRequest $request): WP_REST_Response => $this->likers($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `getPostLikes`.
     *
     * @throws DatabaseError
     */
    private function likers(ApiRequest $request): WP_REST_Response
    {
        $request->requireUser();
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            return $this->message(400, 'Invalid entity ID.');
        }
        $post = $this->posts->findActiveByEntity($entity);
        if (null === $post) {
            return $this->message(404, 'Post not found.');
        }
        $likers = $this->cache->remember(
            'likers:' . $post->id,
            [CacheService::post($post->id)],
            60,
            fn (): array => $this->list($post)
        );
        $viewer = $this->marks->viewer($request->user);
        if (null !== $viewer) {
            $likers = $this->relations->appendFlags($likers, $viewer, 'profileId');
        }

        return $this->json([
            'totalLikes' => $post->likesCount,
            'viewsCount' => $post->viewsCount,
            'displayedLikes' => count($likers),
            'likes' => $likers,
        ]);
    }

    /**
     * The like-list items of the post's latest likes, with the original's defaults for missing fields.
     *
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function list(PostRecord $post): array
    {
        $likes = $this->likes->pageByTarget('post', $post->id, null, self::LIMIT);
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
                'locale' => $profile->locale ?? 'es',
                'created_at' => '' !== $profile->createdAt
                    ? ApiDate::fromSql($profile->createdAt)
                    : ApiDate::fromMilliseconds($this->clock->milliseconds()),
            ];
        }

        return $items;
    }
}
