<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;

/**
 * The publication of a held comment when a moderator approves it (plan specs/audio-comments.md §6.2): what its
 * creation deferred, dated now. Its activity rows (the author's own, the post author's, the mentions or the reply's,
 * with their e-mails and push) and COMMENT_CREATED with the mentioned profiles, through CommentWrites::announce(),
 * inside the approval's transaction. A comment whose post or author no longer exists is published without them.
 */
final class HeldComments
{
    /**
     * @param PostRepository    $posts    The comment's post.
     * @param ProfileRepository $profiles Its author.
     * @param CommentRepository $comments The parent of a reply.
     * @param CommentWrites     $writes   What publication causes.
     */
    public function __construct(
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private CommentRepository $comments,
        private CommentWrites $writes
    ) {
    }

    /**
     * Announces an approved comment.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    public function publish(CommentRecord $approved): void
    {
        $post = $this->posts->findById($approved->post);
        $author = $this->profiles->findById($approved->profileId);
        if (null === $post || null === $author) {
            return;
        }
        $parent = null === $approved->parent ? null : $this->comments->findById($approved->parent);
        if (null !== $approved->parent && null === $parent) {
            return;
        }
        $this->writes->announce($author, $post, $parent, $approved);
    }
}
