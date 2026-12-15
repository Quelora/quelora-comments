<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Privacy;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Privacy\PersonalDataQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;

/**
 * Removes the rows that tie a member to content and to other members: likes given, bookmarks, shares, blocks made
 * and blocks of the member, follows both ways and follow requests sent or received (decision D89), the member's
 * report entries, every activity the member made or received, and the member's push subscriptions (decision D141).
 *
 * Each removal goes through the repository that keeps its counters (decision D6), so the §12.3 formulas still hold:
 * the liked target's and the member's `likesCount`, the member's `bookmarksCount` and `sharesCount`, the blocker's
 * `blockedCount`, and the other member's `followersCount` or `followingCount`. A post's share total is kept, as for
 * any share (its recount is `GREATEST(stored, rows)`). A report left without entries is removed with its last one.
 * Activities have no counter.
 */
final class RelationErasure implements ErasureStep
{
    /**
     * @param PersonalDataQuery  $rows       The member's rows still to remove.
     * @param LikeRepository     $likes      Likes and their counters.
     * @param BookmarkRepository $bookmarks  Bookmarks and their counter.
     * @param ShareRepository    $shares     Shares and their counter.
     * @param BlockRepository    $blocks     Blocks and their counter.
     * @param FollowRepository   $follows    Follows and their counters, follow requests.
     * @param ReportRepository   $reports    Report entries.
     * @param ActivityRepository $activities Activity rows.
     * @param CommentRepository  $comments   The posts of liked comments, whose likers lists change.
     * @param CacheService       $cache      Versions to bump.
     * @param PushSubscriptionRepository|null $push The member's push subscriptions; null leaves none to remove.
     */
    public function __construct(
        private PersonalDataQuery $rows,
        private LikeRepository $likes,
        private BookmarkRepository $bookmarks,
        private ShareRepository $shares,
        private BlockRepository $blocks,
        private FollowRepository $follows,
        private ReportRepository $reports,
        private ActivityRepository $activities,
        private CommentRepository $comments,
        private CacheService $cache,
        private ?PushSubscriptionRepository $push = null
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function erase(ProfileRecord $profile, int $limit): int
    {
        $kinds = [
            fn (int $left): int => $this->likes($profile, $left),
            fn (int $left): int => $this->bookmarks($profile, $left),
            fn (int $left): int => $this->shares($profile, $left),
            fn (int $left): int => $this->blocks($profile, $left),
            fn (int $left): int => $this->follows($profile, $left),
            fn (int $left): int => $this->followRequests($profile, $left),
            fn (int $left): int => $this->reportEntries($profile, $left),
            fn (int $left): int => $this->activities($profile, $left),
            fn (int $left): int => null === $this->push || $left < 1
                ? 0
                : $this->push->deleteForProfile($profile->id, $left),
        ];
        $handled = 0;
        foreach ($kinds as $kind) {
            $left = $limit - $handled;
            $done = $kind($left);
            $handled += $done;
            if ($done >= $left) {
                // This kind may have more rows: the next call starts again from the first kind with rows left.
                break;
            }
        }

        return $handled;
    }

    /**
     * Likes given: the target's and the member's counters go down; the threads showing the targets change.
     *
     * @throws DatabaseError
     */
    private function likes(ProfileRecord $profile, int $limit): int
    {
        $likes = $this->rows->likes($profile->id, 0, $limit);
        $comments = [];
        foreach ($likes as $like) {
            $this->likes->delete($like);
            if (LikeRecord::TYPE_POST === $like->fkType) {
                $this->cache->bump(CacheService::post($like->fkId));
            } else {
                $comments[] = $like->fkId;
            }
        }
        $posts = [];
        foreach ($this->comments->findByIds($comments) as $comment) {
            $posts[$comment->post] = true;
        }
        foreach (array_keys($posts) as $post) {
            $this->cache->bump(CacheService::post((string) $post));
        }

        return count($likes);
    }

    /**
     * @throws DatabaseError
     */
    private function bookmarks(ProfileRecord $profile, int $limit): int
    {
        $bookmarks = $this->rows->bookmarks($profile->id, 0, $limit);
        foreach ($bookmarks as $bookmark) {
            $this->bookmarks->delete($bookmark);
        }

        return count($bookmarks);
    }

    /**
     * @throws DatabaseError
     */
    private function shares(ProfileRecord $profile, int $limit): int
    {
        $shares = $this->rows->shares($profile->id, 0, $limit);
        foreach ($shares as $share) {
            $this->shares->delete($share);
        }

        return count($shares);
    }

    /**
     * Blocks the member made and blocks of the member by others: the other member's lists change too.
     *
     * @throws DatabaseError
     */
    private function blocks(ProfileRecord $profile, int $limit): int
    {
        $blocks = $this->rows->blocksInvolving($profile->id, $limit);
        foreach ($blocks as $block) {
            $this->blocks->unblock($block->blockerId, $block->blockedId);
            $other = $block->blockerId === $profile->id ? $block->blockedId : $block->blockerId;
            $this->cache->bump(CacheService::profile($other));
        }

        return count($blocks);
    }

    /**
     * Follows both ways: the other member's `followersCount` or `followingCount` goes down with the row, and their
     * lists change.
     *
     * @throws DatabaseError
     */
    private function follows(ProfileRecord $profile, int $limit): int
    {
        $follows = $this->rows->follows($profile->id, 0, $limit);
        foreach ($follows as $follow) {
            $this->follows->delete($follow);
            $other = $follow->followerId === $profile->id ? $follow->profileId : $follow->followerId;
            $this->cache->bump(CacheService::profile($other));
        }

        return count($follows);
    }

    /**
     * Follow requests sent or received, whatever their status: the other member's pending list changes.
     *
     * @throws DatabaseError
     */
    private function followRequests(ProfileRecord $profile, int $limit): int
    {
        $requests = $this->rows->followRequests($profile->id, 0, $limit);
        foreach ($requests as $request) {
            $this->follows->deleteRequest($request);
            $other = $request->profileId === $profile->id ? $request->targetId : $request->profileId;
            $this->cache->bump(CacheService::profile($other));
        }

        return count($requests);
    }

    /**
     * @throws DatabaseError
     */
    private function reportEntries(ProfileRecord $profile, int $limit): int
    {
        $entries = $this->rows->reportEntries($profile->id, 0, $limit);
        foreach ($entries as $entry) {
            $this->reports->removeEntry($entry);
        }

        return count($entries);
    }

    /**
     * @throws DatabaseError
     */
    private function activities(ProfileRecord $profile, int $limit): int
    {
        return $this->activities->deleteInvolving($profile->id, $profile->author, $limit);
    }
}
