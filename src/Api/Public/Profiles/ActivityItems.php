<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Profiles;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Blocks\BlockRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Shares\ShareRecord;
use Quelora\Comments\Infrastructure\Http\ApiDate;

/**
 * The items of a profile's lists (specs/public-api.md §6, "Activity item shapes"): CommentItem, LikeItem, ShareItem,
 * BookmarkItem and BlockedItem, built from their rows with the posts, comments and profiles they point to read in
 * one batch per list.
 *
 * Items whose post is gone or in the trash are dropped, as are likes of comments that are no longer visible: the
 * original dropped what it could not find, and a trashed post hides its comments everywhere (decision D9). A page
 * can therefore be shorter than its limit. `authorOwner` depends on the viewer: it is false here and set by
 * withOwnership(), so the same items can be cached for every viewer.
 */
final class ActivityItems
{
    /**
     * @param PostRepository    $posts    The posts the items refer to.
     * @param CommentRepository $comments The liked comments.
     * @param ProfileRepository $profiles The authors of liked comments, the blocked profiles.
     */
    public function __construct(
        private PostRepository $posts,
        private CommentRepository $comments,
        private ProfileRepository $profiles
    ) {
    }

    /**
     * CommentItems of the owner's comments.
     *
     * @param list<CommentRecord> $comments
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function comments(ProfileRecord $owner, array $comments): array
    {
        $posts = $this->posts->findActiveByIds(array_map(static fn (CommentRecord $c): string => $c->post, $comments));
        $items = [];
        foreach ($comments as $comment) {
            $post = $posts[$comment->post] ?? null;
            if (null === $post || !$comment->visible) {
                continue;
            }
            $date = ApiDate::fromSql($comment->createdAt);
            $items[] = [
                '_id' => $comment->id,
                'replyId' => $comment->parent,
                'entity' => $comment->entity,
                'text' => $comment->text,
                'created_at' => $date,
                'madeAt' => $date,
                'author' => ProfileStubs::related($owner),
                'authorOwner' => false,
                'referer' => self::referer($post, true),
            ];
        }

        return $items;
    }

    /**
     * LikeItems of the owner's likes: posts and comments.
     *
     * @param list<LikeRecord> $likes
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function likes(ProfileRecord $owner, array $likes): array
    {
        $commentIds = [];
        $postIds = [];
        foreach ($likes as $like) {
            if ('comment' === $like->fkType) {
                $commentIds[] = $like->fkId;
            } else {
                $postIds[] = $like->fkId;
            }
        }
        $comments = [] === $commentIds ? [] : $this->comments->findByIds($commentIds);
        foreach ($comments as $comment) {
            $postIds[] = $comment->post;
        }
        $posts = [] === $postIds ? [] : $this->posts->findActiveByIds($postIds);
        $authorIds = array_values(array_map(static fn (CommentRecord $c): string => $c->profileId, $comments));
        $authors = [] === $authorIds ? [] : $this->profiles->findByIds($authorIds);

        $items = [];
        foreach ($likes as $like) {
            $item = 'comment' === $like->fkType
                ? self::commentLike($like, $comments[$like->fkId] ?? null, $posts, $authors)
                : self::postLike($owner, $like, $posts[$like->fkId] ?? null);
            if (null !== $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * ShareItems: `entity` is the shared post itself.
     *
     * @param list<ShareRecord> $shares
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function shares(array $shares): array
    {
        $posts = $this->posts->findActiveByIds(array_map(static fn (ShareRecord $s): string => $s->postId, $shares));
        $items = [];
        foreach ($shares as $share) {
            $post = $posts[$share->postId] ?? null;
            if (null !== $post) {
                $items[] = [
                    '_id' => $share->id,
                    'madeAt' => ApiDate::fromSql($share->createdAt),
                    'entity' => self::postObject($post),
                ];
            }
        }

        return $items;
    }

    /**
     * BookmarkItems.
     *
     * @param list<BookmarkRecord> $bookmarks
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function bookmarks(array $bookmarks): array
    {
        $posts = $this->posts->findActiveByIds(
            array_map(static fn (BookmarkRecord $b): string => $b->postId, $bookmarks)
        );
        $items = [];
        foreach ($bookmarks as $bookmark) {
            $post = $posts[$bookmark->postId] ?? null;
            if (null !== $post) {
                $items[] = [
                    '_id' => $bookmark->id,
                    'created_at' => ApiDate::fromSql($bookmark->createdAt),
                    'post' => self::postObject($post),
                ];
            }
        }

        return $items;
    }

    /**
     * BlockedItems, in the order of the blocks; blocks of profiles that no longer exist are left out (the original
     * sent null for them, which the widget cannot render).
     *
     * @param list<BlockRecord> $blocks
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function blocked(array $blocks): array
    {
        $ids = array_map(static fn (BlockRecord $b): string => $b->blockedId, $blocks);
        $profiles = [] === $ids ? [] : $this->profiles->findByIds($ids);
        $items = [];
        foreach ($blocks as $block) {
            $profile = $profiles[$block->blockedId] ?? null;
            if (null !== $profile) {
                $items[] = ProfileStubs::stub($profile);
            }
        }

        return $items;
    }

    /**
     * Sets `authorOwner` on the items that carry it: whether the item's author is the viewer.
     *
     * @param list<array<string, mixed>> $items
     * @param string|null $viewerAuthor The viewer's author hash; null when the viewer has no profile yet.
     * @return list<array<string, mixed>>
     */
    public static function withOwnership(array $items, ?string $viewerAuthor): array
    {
        foreach ($items as $index => $item) {
            if (array_key_exists('authorOwner', $item)) {
                $author = is_array($item['author'] ?? null) ? ($item['author']['author'] ?? null) : null;
                $items[$index]['authorOwner'] = null !== $viewerAuthor && $author === $viewerAuthor;
            }
        }

        return $items;
    }

    /**
     * The LikeItem of a liked post, or null when the post is gone.
     *
     * @return array<string, mixed>|null
     */
    private static function postLike(ProfileRecord $owner, LikeRecord $like, ?PostRecord $post): ?array
    {
        if (null === $post) {
            return null;
        }
        $date = ApiDate::fromSql($like->createdAt);

        return [
            '_id' => $like->id,
            'fk_type' => 'post',
            'madeAt' => $date,
            'created_at' => $date,
            'author' => ProfileStubs::stub($owner),
            'referer' => self::referer($post, true),
        ] + self::withoutNulls([
            'title' => $post->title ?? $post->description,
            'link' => $post->link,
            'description' => $post->description,
        ]);
    }

    /**
     * The LikeItem of a liked comment, or null when the comment or its post is gone or the comment is hidden.
     *
     * @param array<string, PostRecord>    $posts
     * @param array<string, ProfileRecord> $authors
     * @return array<string, mixed>|null
     */
    private static function commentLike(LikeRecord $like, ?CommentRecord $comment, array $posts, array $authors): ?array
    {
        $post = null === $comment ? null : ($posts[$comment->post] ?? null);
        if (null === $comment || null === $post || !$comment->visible) {
            return null;
        }
        $author = $authors[$comment->profileId] ?? null;
        $date = ApiDate::fromSql($like->createdAt);

        return [
            '_id' => $like->id,
            'fk_type' => 'comment',
            'madeAt' => $date,
            'created_at' => $date,
            'text' => $comment->text,
            'author' => null === $author ? ProfileStubs::UNKNOWN : ProfileStubs::related($author),
            'authorOwner' => false,
            'referer' => self::referer($post, false),
            'entity' => $comment->entity,
            'replyId' => $comment->parent,
        ];
    }

    /**
     * The `referer` of an item: the post, titled by its description when it has no title.
     *
     * @return array<string, string>
     */
    private static function referer(PostRecord $post, bool $withDescription): array
    {
        $referer = ['_id' => $post->id, 'title' => $post->title ?? $post->description, 'link' => $post->link];
        if ($withDescription) {
            $referer['description'] = $post->description;
        }

        return self::withoutNulls($referer);
    }

    /**
     * The post object of shares and bookmarks. Posts have no author, so it is the original's "unknown" author.
     *
     * @return array<string, mixed>
     */
    private static function postObject(PostRecord $post): array
    {
        return self::withoutNulls([
            '_id' => $post->id,
            'title' => $post->title,
            'link' => $post->link,
            'description' => $post->description,
            'type' => $post->type,
            'created_at' => ApiDate::fromSql($post->createdAt),
        ]) + ['author' => ProfileStubs::UNKNOWN];
    }

    /**
     * The fields that have a value: unset fields of a Mongo document were absent from its JSON.
     *
     * @template T
     * @param array<string, T|null> $fields
     * @return array<string, T>
     */
    private static function withoutNulls(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value): bool => null !== $value);
    }
}
