<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadQuery;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\ThreadSort;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Http\KeysetPage;

/**
 * The guest bodies of `/thread`, `/replies` and `/nested` (specs/public-api.md §4.1-§4.3), cached 60 s under the
 * post's version (decision D70): any write to the post makes them unreachable at once. Smart scores are computed
 * as of the moment the body is built, so a cached page keeps one consistent ranking. A moderator's bodies
 * (specs/frontend-moderation.md §5) are built and cached apart, under keys of their own.
 */
final class ThreadPages
{
    /**
     * Seconds a guest body lives: the original's guest TTL.
     */
    private const TTL = 60;

    /**
     * @param ThreadQuery      $query     Pages and trees of comments.
     * @param CommentPresenter $presenter Comment objects.
     * @param CacheService     $cache     Versioned cache.
     * @param Clock            $clock     The time smart scores are computed at.
     */
    public function __construct(
        private ThreadQuery $query,
        private CommentPresenter $presenter,
        private CacheService $cache,
        private Clock $clock
    ) {
    }

    /**
     * The `/thread` body.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function thread(
        PostRecord $post,
        string $sort,
        ?string $cursor,
        bool $includeLast,
        bool $moderator = false
    ): array {
        $key = sprintf('thread:%s:%s:%s:%d', $post->id, $sort, $cursor ?? '', $includeLast ? 1 : 0)
            . self::view($moderator);

        return $this->cache->remember($key, [CacheService::post($post->id)], self::TTL, function () use (
            $post,
            $sort,
            $cursor,
            $includeLast,
            $moderator
        ): array {
            $rows = $this->query->topLevel(
                $post->id,
                $sort,
                $cursor,
                $includeLast,
                $includeLast ? KeysetPage::SIZE : KeysetPage::fetchSize(),
                $this->asOf(),
                $moderator
            );
            $page = $includeLast ? KeysetPage::withoutMore($rows) : KeysetPage::fromRows($rows);

            return [
                'entity' => $post->entity,
                'likes' => $post->likesCount,
                'shares' => $post->sharesCount,
                'comments' => [
                    'total' => $post->commentCount,
                    'hasMore' => $page->hasMore,
                    'list' => $this->present($page->items, $moderator),
                    'lastCommentId' => $page->last()?->id,
                ],
            ];
        });
    }

    /**
     * The `/replies` body.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function replies(
        PostRecord $post,
        CommentRecord $parent,
        string $sort,
        ?string $cursor,
        bool $includeLast,
        bool $moderator = false
    ): array {
        $key = sprintf('replies:%s:%s:%s:%d', $parent->id, $sort, $cursor ?? '', $includeLast ? 1 : 0)
            . self::view($moderator);

        return $this->cache->remember($key, [CacheService::post($post->id)], self::TTL, function () use (
            $post,
            $parent,
            $sort,
            $cursor,
            $includeLast,
            $moderator
        ): array {
            $rows = $this->query->replies(
                $parent->id,
                $sort,
                $cursor,
                $includeLast,
                $includeLast ? KeysetPage::SIZE : KeysetPage::fetchSize(),
                $this->asOf(),
                $moderator
            );
            $page = $includeLast ? KeysetPage::withoutMore($rows) : KeysetPage::fromRows($rows);

            return [
                'entity' => $post->entity,
                'commentId' => $parent->id,
                'comments' => [
                    'list' => $this->present($page->items, $moderator),
                    'totalReplies' => $parent->repliesCount,
                    'hasMore' => $page->hasMore,
                    'lastCommentId' => $page->last()?->id,
                ],
            ];
        });
    }

    /**
     * The tree of `/nested` under a root: its direct children with their own children attached, each level in the
     * chosen order (`getNestedComments` steps 2-4). The root itself is not part of it.
     *
     * @return array{totalReplies: int, list: list<array<string, mixed>>}
     * @throws DatabaseError
     */
    public function nested(CommentRecord $root, string $sort, bool $moderator = false): array
    {
        $key = sprintf('nested:%s:%s', $root->id, $sort) . self::view($moderator);

        return $this->cache->remember($key, [CacheService::post($root->post)], self::TTL, function () use (
            $root,
            $sort,
            $moderator
        ): array {
            $descendants = self::sorted($this->query->descendants($root->id, $this->asOf(), $moderator), $sort);
            $nodes = [];
            $children = [];
            foreach ($this->present($descendants, $moderator) as $index => $node) {
                $nodes[$descendants[$index]->id] = $node;
                $children[(string) $descendants[$index]->parent][] = $descendants[$index]->id;
            }
            $list = self::attach($root->id, $nodes, $children);

            return ['totalReplies' => count($list), 'list' => $list];
        });
    }

    /**
     * The children of a node, each with `replies: {totalReplies, hasMore: false, list}`.
     *
     * @param array<string, array<string, mixed>> $nodes    Formatted comments by id.
     * @param array<string, list<string>>         $children Child ids by parent id, in order.
     * @return list<array<string, mixed>>
     */
    private static function attach(string $parentId, array $nodes, array $children): array
    {
        $list = [];
        foreach ($children[$parentId] ?? [] as $id) {
            $replies = self::attach($id, $nodes, $children);
            $list[] = $nodes[$id] + ['replies' => [
                'totalReplies' => count($replies),
                'hasMore' => false,
                'list' => $replies,
            ]];
        }

        return $list;
    }

    /**
     * Descendants in the order of the original's in-memory sort; `_id` breaks the ties it left to the database.
     *
     * @param list<CommentRecord> $comments
     * @return list<CommentRecord>
     */
    private static function sorted(array $comments, string $sort): array
    {
        usort($comments, static function (CommentRecord $a, CommentRecord $b) use ($sort): int {
            return match ($sort) {
                ThreadSort::NEWEST => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id],
                ThreadSort::OLDEST => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id],
                ThreadSort::TOP => [$b->likesCount, $b->id] <=> [$a->likesCount, $a->id],
                default => [$b->rankingScore, $b->id] <=> [$a->rankingScore, $a->id],
            };
        });

        return $comments;
    }

    /**
     * The comments as guests read them, or as a moderator does.
     *
     * @param list<CommentRecord> $comments
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    private function present(array $comments, bool $moderator): array
    {
        return $moderator ? $this->presenter->presentForModerator($comments) : $this->presenter->present($comments);
    }

    /**
     * The suffix of a cache key: a moderator's body is kept apart from the guests' (specs/frontend-moderation.md
     * §5.2), under the same post version.
     */
    private static function view(bool $moderator): string
    {
        return $moderator ? ':moderator' : '';
    }

    /**
     * The time smart scores are computed at: now, fixed for the whole body.
     */
    private function asOf(): string
    {
        return SqlDateTime::fromMilliseconds($this->clock->milliseconds());
    }
}
