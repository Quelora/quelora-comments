<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Reactions;

use Quelora\Comments\Domain\Notifications\CommentActivities;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeToggle;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Transaction;

/**
 * The like toggle of a comment (`likeComment`, specs/services.md §8.5). The caller has checked the post, its rules,
 * the comment and the profile.
 *
 * A like notifies the comment's author (specs/services.md §14.1, `onCommentLiked`), in the transaction of the like;
 * removing it notifies nobody and retracts nothing, as in the original. Self-likes count and notify nobody.
 *
 * Both directions are told to the extensions after the commit (DomainEvent LIKE_ADDED, LIKE_REMOVED, with the like
 * row's id and the comment's author as target); a like a concurrent request stored first is not.
 */
final class CommentLikes
{
    /**
     * @param LikeRepository    $likes       Like rows and both counters.
     * @param CommentActivities $activities  The author's `like` row.
     * @param Transaction       $transaction The like and its activity together.
     * @param CacheService      $cache       Versions to bump.
     * @param DomainEvents|null $events      The extensions' domain events, on the same transaction; null for none.
     */
    public function __construct(
        private LikeRepository $likes,
        private CommentActivities $activities,
        private Transaction $transaction,
        private CacheService $cache,
        private ?DomainEvents $events = null
    ) {
    }

    /**
     * Likes the comment, or removes the profile's like. `likesCount` is null when a concurrent like of the same
     * profile won (the caller answers the count it read).
     *
     * @throws DatabaseError
     */
    public function toggle(CommentRecord $comment, ProfileRecord $profile): LikeToggle
    {
        try {
            $toggle = $this->transaction->run(function () use ($comment, $profile): LikeToggle {
                $toggle = $this->likes->toggle($profile->id, LikeRecord::TYPE_COMMENT, $comment->id);
                if ($toggle->liked) {
                    $this->activities->liked($profile, $comment);
                }
                $this->raise($toggle, $comment, $profile);

                return $toggle;
            });
        } catch (DuplicateRow) {
            // The same profile liked it in a concurrent request (a retried submit): it ends up liked, as intended.
            $toggle = new LikeToggle(true, null);
        }
        $this->cache->bump(CacheService::post($comment->post));
        $this->cache->bump(CacheService::profile($profile->id));

        return $toggle;
    }

    /**
     * LIKE_ADDED or LIKE_REMOVED; the comment's author is the liker's own row on a self-like, else read when the
     * event is delivered.
     */
    private function raise(LikeToggle $toggle, CommentRecord $comment, ProfileRecord $profile): void
    {
        $likeId = $toggle->likeId;
        if (null === $likeId || null === $this->events) {
            return;
        }
        $type = $toggle->liked ? DomainEvent::LIKE_ADDED : DomainEvent::LIKE_REMOVED;
        $this->events->raise($type, fn (string $id, string $at): DomainEvent => new DomainEvent(
            $id,
            $type,
            $at,
            actor: EventMember::of($profile),
            target: $comment->profileId === $profile->id
                ? EventMember::of($profile)
                : $this->events?->member($comment->profileId),
            postId: $comment->post,
            entity: $comment->entity,
            commentId: $comment->id,
            parentId: $comment->parent,
            likeId: $likeId,
            likeTargetType: LikeRecord::TYPE_COMMENT,
            likeTargetId: $comment->id
        ));
    }
}
