<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Reactions;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeToggle;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Likes and shares of a post (`likePost`, `sharePost`; specs/public-api.md §4.6, §4.7). The caller has checked the
 * post, its rules and the profile.
 *
 * Each write records the actor's own activity row (decision D7; specs/services.md §14.3, "self-like" and
 * "self-share"): posts have no community author to notify, and removing a like records nothing, as in the original.
 * Afterwards the post's and the profile's cached reads are invalidated (decision D70), and the extensions hear of
 * the write (DomainEvent LIKE_ADDED, LIKE_REMOVED with the like row's id, POST_SHARED): each write is committed when
 * its repository returns.
 */
final class PostReactions
{
    /**
     * Length of the post title kept in an activity preview, before the `...` the original appends.
     */
    private const PREVIEW_LENGTH = 50;

    /**
     * @param LikeRepository     $likes      Like rows and counters.
     * @param ShareRepository    $shares     Share rows and counters.
     * @param ActivityRepository $activities Activity rows.
     * @param CacheService       $cache      Versions to bump.
     * @param ObjectIdGenerator  $ids        Activity ids.
     * @param Clock              $clock      Activity dates.
     * @param DomainEvents|null  $events     The extensions' domain events; null for none.
     */
    public function __construct(
        private LikeRepository $likes,
        private ShareRepository $shares,
        private ActivityRepository $activities,
        private CacheService $cache,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        private ?DomainEvents $events = null
    ) {
    }

    /**
     * Likes the post, or removes the profile's like. `likesCount` is the post's count afterwards, or null when a
     * concurrent like of the same profile won.
     *
     * @throws DatabaseError
     */
    public function toggleLike(PostRecord $post, ProfileRecord $profile): LikeToggle
    {
        try {
            $toggle = $this->likes->toggle($profile->id, LikeRecord::TYPE_POST, $post->id);
        } catch (DuplicateRow) {
            // A concurrent request of the same profile (the widget retries on timeouts) liked the post first: the
            // post ends up liked, as one of the two toggles intended. The count is unknown here (null).
            $toggle = new LikeToggle(true, null);
        }
        if ($toggle->liked) {
            $this->record('like', $post, $profile);
        }
        $this->invalidate($post, $profile);
        $likeId = $toggle->likeId;
        if (null !== $likeId) {
            $type = $toggle->liked ? DomainEvent::LIKE_ADDED : DomainEvent::LIKE_REMOVED;
            $this->events?->raise($type, static fn (string $id, string $at): DomainEvent => new DomainEvent(
                $id,
                $type,
                $at,
                actor: EventMember::of($profile),
                postId: $post->id,
                entity: $post->entity,
                likeId: $likeId,
                likeTargetType: LikeRecord::TYPE_POST,
                likeTargetId: $post->id
            ));
        }

        return $toggle;
    }

    /**
     * Records one more share of the post by the profile (every call counts, as in the original).
     *
     * @return int The post's `sharesCount` afterwards.
     * @throws DatabaseError
     */
    public function share(PostRecord $post, ProfileRecord $profile): int
    {
        $count = $this->shares->share($profile->id, $post->id) ?? $post->sharesCount + 1;
        $this->record('share', $post, $profile);
        $this->invalidate($post, $profile);
        $this->events?->raise(
            DomainEvent::POST_SHARED,
            static fn (string $id, string $at): DomainEvent => new DomainEvent(
                $id,
                DomainEvent::POST_SHARED,
                $at,
                actor: EventMember::of($profile),
                postId: $post->id,
                entity: $post->entity
            )
        );

        return $count;
    }

    /**
     * The actor's activity row about their own action on the post.
     *
     * @param string $action `like` or `share`.
     * @throws DatabaseError
     */
    private function record(string $action, PostRecord $post, ProfileRecord $profile): void
    {
        $this->activities->insert(new ActivityRecord(
            id: $this->ids->generate(),
            author: $profile->author,
            targetProfileId: $profile->id,
            profileId: $profile->id,
            authorUsername: $profile->name,
            actionType: $action,
            createdAt: SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
            picture: $profile->picture,
            targetType: 'post',
            targetId: $post->id,
            targetPreview: mb_substr((string) $post->title, 0, self::PREVIEW_LENGTH) . '...',
            referencesEntity: $post->entity
        ));
    }

    /**
     * Bumps the versions of what the write changed: the post's counters and the profile's.
     */
    private function invalidate(PostRecord $post, ProfileRecord $profile): void
    {
        $this->cache->bump(CacheService::post($post->id));
        $this->cache->bump(CacheService::profile($profile->id));
    }
}
