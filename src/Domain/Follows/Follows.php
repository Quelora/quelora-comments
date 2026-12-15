<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Follows;

use Quelora\Comments\Domain\Notifications\FollowActivities;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Transaction;

/**
 * Following another member (decision D89; specs/public-api.md §6, `followUser`, `unfollowUser`,
 * `cancelFollowRequest`, `approveFollowRequest`).
 *
 * A member whose `followerApproval` is on (the default) is asked first: the follow waits for their approval as a
 * pending request. Otherwise the follow is stored at once. Each write stores its activity row and queues its e-mail
 * in the same transaction (FollowActivities), and moves both members' cache versions, as the original invalidated
 * both profiles.
 *
 * Unlike the original, a member cannot follow or ask to follow someone they blocked or who blocked them (the
 * porting notes' recommendation): blocking ends every follow and request between the two (MemberBlocks), and a
 * new one would undo that.
 */
final class Follows
{
    /** The follow is stored. */
    public const FOLLOWED = 'followed';

    /** A request now waits for the target's approval. */
    public const REQUESTED = 'requested';

    /** The actor already follows the target. */
    public const ALREADY_FOLLOWING = 'already-following';

    /** The actor's request to the target is still pending. */
    public const ALREADY_REQUESTED = 'already-requested';

    /** The actor and the target are the same member. */
    public const SELF = 'self';

    /** One of the two blocked the other. */
    public const BLOCKED = 'blocked';

    /**
     * @param FollowRepository $follows     Follows, requests and their counters.
     * @param BlockRepository  $blocks      Who blocked whom.
     * @param FollowActivities $activities  The rows and e-mails of follows.
     * @param Transaction      $transaction One transaction per write and its activity.
     * @param CacheService     $cache       Versions to bump.
     */
    public function __construct(
        private FollowRepository $follows,
        private BlockRepository $blocks,
        private FollowActivities $activities,
        private Transaction $transaction,
        private CacheService $cache
    ) {
    }

    /**
     * `followUser`: follows the target, or asks to when the target approves followers.
     *
     * @return string One of FOLLOWED, REQUESTED, ALREADY_FOLLOWING, ALREADY_REQUESTED, SELF, BLOCKED.
     * @throws DatabaseError
     */
    public function follow(ProfileRecord $actor, ProfileRecord $target): string
    {
        if ($actor->id === $target->id) {
            return self::SELF;
        }
        if ($this->blocks->isBlocked($actor->id, $target->id) || $this->blocks->isBlocked($target->id, $actor->id)) {
            return self::BLOCKED;
        }
        try {
            $outcome = $this->transaction->run(function () use ($actor, $target): string {
                if (null !== $this->follows->find($actor->id, $target->id, true)) {
                    return self::ALREADY_FOLLOWING;
                }
                if ($target->settings->privacyFollowerApproval) {
                    if (null === $this->follows->request($actor->id, $target->id)) {
                        return self::ALREADY_REQUESTED;
                    }
                    $this->activities->requested($actor, $target);

                    return self::REQUESTED;
                }
                if (null === $this->follows->follow($actor->id, $target->id)) {
                    return self::ALREADY_FOLLOWING;
                }
                // A request sent while the target still approved followers has nothing left to wait for.
                $this->follows->cancelRequest($actor->id, $target->id);
                $this->activities->followed($actor, $target);

                return self::FOLLOWED;
            });
        } catch (DuplicateRow) {
            // A concurrent request (a double click) stored the same follow first.
            return self::ALREADY_FOLLOWING;
        }
        if (self::FOLLOWED === $outcome || self::REQUESTED === $outcome) {
            $this->invalidate($actor, $target);
        }

        return $outcome;
    }

    /**
     * `unfollowUser`: stops following the target; false when the actor did not follow them.
     *
     * @throws DatabaseError
     */
    public function unfollow(ProfileRecord $actor, ProfileRecord $target): bool
    {
        $removed = $this->follows->unfollow($actor->id, $target->id);
        if ($removed) {
            $this->invalidate($actor, $target);
        }

        return $removed;
    }

    /**
     * `cancelFollowRequest`: withdraws the actor's pending request to the target; false when none was pending. The
     * request's activity row stays (FollowActivities).
     *
     * @throws DatabaseError
     */
    public function cancel(ProfileRecord $actor, ProfileRecord $target): bool
    {
        $cancelled = $this->follows->cancelRequest($actor->id, $target->id);
        if ($cancelled) {
            $this->invalidate($actor, $target);
        }

        return $cancelled;
    }

    /**
     * `approveFollowRequest`: the owner approves or rejects the pending request of the requester. An approval
     * stores the follow and tells the requester.
     *
     * @return bool|null Whether it was approved; null when no request was pending.
     * @throws DatabaseError
     */
    public function answer(ProfileRecord $owner, ProfileRecord $requester, bool $approve): ?bool
    {
        try {
            $answered = $this->transaction->run(function () use ($owner, $requester, $approve): bool {
                if (null === $this->follows->answer($requester->id, $owner->id, $approve)) {
                    return false;
                }
                if ($approve) {
                    $this->activities->approved($owner, $requester);
                }

                return true;
            });
        } catch (DuplicateRow) {
            // A concurrent approval stored the follow first; the request is answered there.
            return $approve;
        }
        if (!$answered) {
            return null;
        }
        $this->invalidate($owner, $requester);

        return $approve;
    }

    /**
     * Bumps both members' versions: their profiles show the lists, counts and flags that changed.
     */
    private function invalidate(ProfileRecord $one, ProfileRecord $other): void
    {
        $this->cache->bump(CacheService::profile($one->id));
        $this->cache->bump(CacheService::profile($other->id));
    }
}
