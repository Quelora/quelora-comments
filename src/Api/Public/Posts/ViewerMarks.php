<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Public\Posts;

use Quelora\Comments\Domain\Identity\AuthenticatedUser;
use Quelora\Comments\Domain\Profiles\UserProfiles;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Bookmarks\BookmarkRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Likes\LikeRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;

/**
 * The signed-in reader's own marks (`authorLiked`, `authorBookmarked`), laid over a body that is the same for
 * every reader and may come from the cache (decision D70). Each overlay is one indexed query; a reader without a
 * profile has liked nothing, and reading never creates the profile.
 */
final class ViewerMarks
{
    /**
     * @param UserProfiles       $users     Finds the reader's profile.
     * @param LikeRepository     $likes     Likes on comments and posts.
     * @param BookmarkRepository $bookmarks Bookmarked posts.
     */
    public function __construct(
        private UserProfiles $users,
        private LikeRepository $likes,
        private BookmarkRepository $bookmarks
    ) {
    }

    /**
     * The reader's profile, or null for a guest or a user who never interacted.
     *
     * @throws DatabaseError
     */
    public function viewer(?AuthenticatedUser $user): ?ProfileRecord
    {
        return null === $user ? null : $this->users->find($user->userId);
    }

    /**
     * Sets `authorLiked` on the comments the reader liked, in nested `replies.list` too.
     *
     * @param list<array<string, mixed>> $comments Formatted comments.
     * @return list<array<string, mixed>>
     * @throws DatabaseError
     */
    public function comments(ProfileRecord $viewer, array $comments): array
    {
        $ids = self::ids($comments);
        if ([] === $ids) {
            return $comments;
        }
        $liked = array_fill_keys($this->likes->likedTargetIds($viewer->id, 'comment', $ids), true);

        return self::mark($comments, $liked);
    }

    /**
     * Whether the reader liked the post (a like on the post's id, `fk_type` post) and bookmarked it.
     *
     * @return array{liked: bool, bookmarked: bool}
     * @throws DatabaseError
     */
    public function post(ProfileRecord $viewer, string $postId): array
    {
        return [
            'liked' => null !== $this->likes->find($viewer->id, 'post', $postId),
            'bookmarked' => null !== $this->bookmarks->find($viewer->id, $postId),
        ];
    }

    /**
     * The posts among these the reader liked and bookmarked, as sets of post ids (`/posts/stats`).
     *
     * @param list<string> $postIds
     * @return array{liked: array<string, true>, bookmarked: array<string, true>}
     * @throws DatabaseError
     */
    public function posts(ProfileRecord $viewer, array $postIds): array
    {
        return [
            'liked' => array_fill_keys($this->likes->likedTargetIds($viewer->id, 'post', $postIds), true),
            'bookmarked' => array_fill_keys($this->bookmarks->bookmarkedPostIds($viewer->id, $postIds), true),
        ];
    }

    /**
     * Ids of the comments and of their nested replies.
     *
     * @param list<array<string, mixed>> $comments
     * @return list<string>
     */
    private static function ids(array $comments): array
    {
        $ids = [];
        foreach ($comments as $comment) {
            $ids[] = (string) $comment['_id'];
            if (isset($comment['replies']['list']) && is_array($comment['replies']['list'])) {
                array_push($ids, ...self::ids($comment['replies']['list']));
            }
        }

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $comments
     * @param array<string, true>        $liked
     * @return list<array<string, mixed>>
     */
    private static function mark(array $comments, array $liked): array
    {
        foreach ($comments as $index => $comment) {
            $comments[$index]['authorLiked'] = isset($liked[(string) $comment['_id']]);
            if (isset($comment['replies']['list']) && is_array($comment['replies']['list'])) {
                $comments[$index]['replies']['list'] = self::mark($comment['replies']['list'], $liked);
            }
        }

        return $comments;
    }
}
