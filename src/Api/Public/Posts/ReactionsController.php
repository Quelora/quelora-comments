<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Domain\Reactions\PostReactions;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `PUT /posts/{entity}/like` and `PUT /posts/{entity}/share` (specs/public-api.md §4.6, §4.7).
 *
 * Checks in the original's order: entity, active post (created from WordPress during a backfill, decision D73),
 * the post's rule, then the caller's profile, created on first interaction. A banned profile cannot write
 * (decision D27, specs/services.md §19). A closed post (`comment_status`) still takes likes and shares: decision
 * D30 closes comment creation only.
 */
final class ReactionsController extends Controller
{
    /**
     * @param PostTargets   $targets   The post and its rules.
     * @param Actors        $actors    The caller's profile.
     * @param PostReactions $reactions The writes.
     */
    public function __construct(
        private PostTargets $targets,
        private Actors $actors,
        private PostReactions $reactions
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
                '/posts/(?P<entity>[^/]+)/like',
                fn (ApiRequest $request): WP_REST_Response => $this->like($request),
                auth: Route::AUTH_REQUIRED
            ),
            new Route(
                'PUT',
                '/posts/(?P<entity>[^/]+)/share',
                fn (ApiRequest $request): WP_REST_Response => $this->share($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `likePost`: a toggle.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function like(ApiRequest $request): WP_REST_Response
    {
        $checked = $this->check($request, 'allow_likes', 'Likes are not allowed.');
        if ($checked instanceof WP_REST_Response) {
            return $checked;
        }
        [$post, $profile] = $checked;
        $toggle = $this->reactions->toggleLike($post, $profile);

        return $this->json([
            'liked' => $toggle->liked,
            'likesCount' => $toggle->likesCount ?? $post->likesCount,
            'message' => $toggle->liked ? 'Like added.' : 'Like removed.',
        ]);
    }

    /**
     * `sharePost`: every call counts.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function share(ApiRequest $request): WP_REST_Response
    {
        $checked = $this->check($request, 'allow_shares', 'Shares are not allowed.');
        if ($checked instanceof WP_REST_Response) {
            return $checked;
        }
        [$post, $profile] = $checked;

        return $this->json([
            'message' => 'Post shared successfully.',
            'sharesCount' => $this->reactions->share($post, $profile),
        ]);
    }

    /**
     * The post and the caller's profile, or the error the first failing check answers.
     *
     * @param string $flag    The `interaction` flag the action needs.
     * @param string $refusal The 403 message when the flag is off.
     * @return array{0: PostRecord, 1: ProfileRecord}|WP_REST_Response
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function check(ApiRequest $request, string $flag, string $refusal): array|WP_REST_Response
    {
        $user = $request->requireUser();
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            return $this->message(400, 'Invalid entity ID.');
        }
        $post = $this->targets->forWrite($entity);
        if (null === $post) {
            return $this->message(404, 'Post not found.');
        }
        if (!$this->targets->allows($post, $flag)) {
            return $this->message(403, $refusal);
        }
        $profile = $this->actors->ensure($user);
        if (null === $profile) {
            return $this->message(404, 'Profile not found.');
        }
        if ($profile->isBanned) {
            return $this->message(403, 'Your account has been suspended.');
        }

        return [$post, $profile];
    }
}
