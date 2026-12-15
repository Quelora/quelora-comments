<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Domain\Posts\PostTargets;
use Quelora\Comments\Domain\Profiles\Actors;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Http\ApiRequest;
use Quelora\Comments\Infrastructure\Http\Controller;
use Quelora\Comments\Infrastructure\Http\Input;
use Quelora\Comments\Infrastructure\Http\Route;
use WP_REST_Response;

/**
 * `POST /profile/{entity}/bookmark` (specs/public-api.md §6): adds the post to the caller's bookmarks, or removes
 * it. Closed posts can be bookmarked, as in the original. A bookmark is private to its owner, so a ban does not
 * stop it (decision D27 covers writes others see). While the post's `interaction.allow_bookmarks` is off, adding one
 * answers 403 `{"message": "Bookmarks are not allowed."}` and removing one still works (decision D132).
 */
final class BookmarksController extends Controller
{
    /** The refusal while the post's bookmarks are off, as the original words the likes and shares switches. */
    public const NOT_ALLOWED = 'Bookmarks are not allowed.';

    /**
     * @param PostTargets        $targets   The bookmarked post, created from WordPress when missing.
     * @param Actors             $actors    The caller's profile, created when missing.
     * @param BookmarkRepository $bookmarks The toggle.
     * @param CacheService       $cache     Versions to bump.
     * @param DomainEvents|null  $events    The extensions' domain events (POST_BOOKMARKED when a bookmark is added);
     *                                      null for none.
     */
    public function __construct(
        private PostTargets $targets,
        private Actors $actors,
        private BookmarkRepository $bookmarks,
        private CacheService $cache,
        private ?DomainEvents $events = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function routes(): array
    {
        return [
            new Route(
                'POST',
                '/profile/(?P<entity>[^/]+)/bookmark',
                fn (ApiRequest $request): WP_REST_Response => $this->toggle($request),
                auth: Route::AUTH_REQUIRED
            ),
        ];
    }

    /**
     * `toggleBookmark`.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    private function toggle(ApiRequest $request): WP_REST_Response
    {
        $user = $request->requireUser();
        $entity = Input::objectId(Input::path($request->wp, 'entity'));
        if (null === $entity) {
            // The original's failed ObjectId cast.
            return $this->json(['status' => 'error', 'message' => 'Internal server error.'], 500);
        }
        $post = $this->targets->forWrite($entity);
        $profile = null === $post ? null : $this->actors->ensure($user);
        if (null === $post || null === $profile) {
            return $this->json(['status' => 'ok', 'message' => 'Post or Profile not found.'], 404);
        }
        // The post's `interaction.allow_bookmarks` (decision D132; the original never checked it): off, a new
        // bookmark is refused with the shape of the other interaction switches, and an existing one can still be
        // removed, since it is private to its owner.
        $allowed = $this->targets->allows($post, 'allow_bookmarks');
        if (!$allowed && null === $this->bookmarks->find($profile->id, $post->id)) {
            return $this->message(403, self::NOT_ALLOWED);
        }
        $attached = $this->bookmarks->toggle($profile->id, $post->id);
        $this->cache->bump(CacheService::profile($profile->id));
        if ($attached) {
            $this->events?->raise(
                DomainEvent::POST_BOOKMARKED,
                static fn (string $id, string $at): DomainEvent => new DomainEvent(
                    $id,
                    DomainEvent::POST_BOOKMARKED,
                    $at,
                    actor: EventMember::of($profile),
                    postId: $post->id,
                    entity: $post->entity
                )
            );
        }

        return $this->json(['status' => 'ok', 'attach' => $attached]);
    }
}
