<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowEntry;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRepository;
use Quelora\Comments\Infrastructure\Http\ApiDate;
use Quelora\Comments\Infrastructure\Http\KeysetPage;

/**
 * A profile's comments, likes, shares and bookmarks, newest first: the first 15 of each inside a profile, and the
 * pages of `GET /profile/{author}/search` (specs/public-api.md §6).
 *
 * The lists inside a profile are the same for every viewer, so they are cached 60 seconds under the profile's
 * version (decision D70): every write that changes them bumps it (the owner's comments, likes, shares, bookmarks,
 * follows, follow requests and edits). Names of other people and post titles inside the items can lag behind by that
 * minute. The viewer's relation flags are set after the cache (FollowRelations::withFlags()).
 */
final class ProfileLists
{
    /**
     * Items per list and per page (`PAGINATION_LIMIT`).
     */
    public const SIZE = 15;

    /**
     * The paged list types of the search.
     */
    public const TYPES = ['comments', 'likes', 'shares', 'bookmarks'];

    /**
     * Followers and followed profiles inside a profile (`FOLLOWER_LIMIT`).
     */
    public const FOLLOWS_SIZE = 25;

    /**
     * Seconds the lists of a profile are cached.
     */
    private const TTL = 60;

    /**
     * @param CommentRepository  $comments  The owner's comments.
     * @param LikeRepository     $likes     The owner's likes.
     * @param ShareRepository    $shares    The owner's shares.
     * @param BookmarkRepository $bookmarks The owner's bookmarks.
     * @param ActivityItems      $items     Turns rows into items.
     * @param CacheService       $cache     Versioned cache.
     * @param FollowRepository   $follows   The owner's followers, followed profiles and pending requests.
     */
    public function __construct(
        private CommentRepository $comments,
        private LikeRepository $likes,
        private ShareRepository $shares,
        private BookmarkRepository $bookmarks,
        private ActivityItems $items,
        private CacheService $cache,
        private FollowRepository $follows
    ) {
    }

    /**
     * The owner's first followers and followed profiles (PageRelItem with `rel_id`, flags false, newest relation
     * first: the first page of `GET /profile/{author}/search?type=follower|followed`, so the widget's "load more"
     * continues after them) and the pending requests to the owner
     * (`{_id, requester: {_id, author, name, picture?}, created_at}`), as P-FULL lists them.
     *
     * @return array{followers: list<array<string, mixed>>, following: list<array<string, mixed>>,
     *               requests: list<array<string, mixed>>}
     * @throws DatabaseError
     */
    public function follows(ProfileRecord $owner): array
    {
        return $this->cache->remember(
            'profile-follows:' . $owner->id,
            [CacheService::profile($owner->id)],
            self::TTL,
            function () use ($owner): array {
                $lists = $this->follows->firstOf($owner->id, self::FOLLOWS_SIZE);
                $related = static fn (FollowEntry $entry): array => ProfileStubs::pageRelated(
                    $entry->profile,
                    $entry->relId
                );

                return [
                    'followers' => array_map($related, $lists['followers']),
                    'following' => array_map($related, $lists['following']),
                    'requests' => array_map(
                        static fn (FollowEntry $entry): array => [
                            '_id' => $entry->relId,
                            'requester' => array_diff_key(
                                ProfileStubs::stub($entry->profile),
                                ['given_name' => true, 'family_name' => true]
                            ),
                            'created_at' => ApiDate::fromSql($entry->createdAt),
                        ],
                        $lists['requests']
                    ),
                ];
            }
        );
    }

    /**
     * The first items of each list, with `authorOwner` still false (see ActivityItems::withOwnership()).
     *
     * @return array{comments: list<array<string, mixed>>, likes: list<array<string, mixed>>,
     *               shares: list<array<string, mixed>>, bookmarks: list<array<string, mixed>>}
     * @throws DatabaseError
     */
    public function firstItems(ProfileRecord $owner): array
    {
        return $this->cache->remember(
            'profile-lists:' . $owner->id,
            [CacheService::profile($owner->id)],
            self::TTL,
            fn (): array => [
                'comments' => $this->page($owner, 'comments', null, '')['items'],
                'likes' => $this->page($owner, 'likes', null, '')['items'],
                'shares' => $this->page($owner, 'shares', null, '')['items'],
                'bookmarks' => $this->page($owner, 'bookmarks', null, '')['items'],
            ]
        );
    }

    /**
     * One page of a list after `$lastId`, filtered by `$query` (an empty query matches everything). `lastId` is
     * the last row read, kept even when its item was dropped, so the next page continues after it.
     *
     * @param string $type One of TYPES.
     * @return array{items: list<array<string, mixed>>, hasMore: bool, lastId: string|null}
     * @throws InvalidArgumentException For another type (a programming error).
     * @throws DatabaseError
     */
    public function page(ProfileRecord $owner, string $type, ?string $lastId, string $query): array
    {
        $fetch = KeysetPage::fetchSize(self::SIZE);
        $id = $owner->id;
        $size = self::SIZE;
        switch ($type) {
            case 'comments':
                $page = KeysetPage::fromRows($this->comments->searchByProfile($id, $lastId, $query, $fetch), $size);
                $items = $this->items->comments($owner, $page->items);
                break;
            case 'likes':
                $page = KeysetPage::fromRows($this->likes->searchByProfile($id, $lastId, $query, $fetch), $size);
                $items = $this->items->likes($owner, $page->items);
                break;
            case 'shares':
                $page = KeysetPage::fromRows($this->shares->searchByProfile($id, $lastId, $query, $fetch), $size);
                $items = $this->items->shares($page->items);
                break;
            case 'bookmarks':
                $page = KeysetPage::fromRows($this->bookmarks->searchByProfile($id, $lastId, $query, $fetch), $size);
                $items = $this->items->bookmarks($page->items);
                break;
            default:
                throw new InvalidArgumentException('Unknown profile list.');
        }

        return ['items' => $items, 'hasMore' => $page->hasMore, 'lastId' => $page->last()?->id];
    }
}
