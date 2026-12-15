<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Quelora\Comments\Domain\Comments\Audio\CommentAudios;
use Quelora\Comments\Domain\Comments\HeldComments;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\DeletedByAuthor;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\NotPending;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\PendingApproval;
use Quelora\Comments\Infrastructure\Database\RowNotFound;

/**
 * A moderator hiding a comment, showing it again or approving a pending one (the original's `Comment.hide` /
 * `Comment.unhide`, specs/data-model.md §5.4), for the admin routes M3 and M4 and for moderation from the thread
 * (specs/frontend-moderation.md §8), which go through these same methods.
 *
 * The rules are the ones the public routes already apply to a removed comment: a hidden comment is invisible and
 * uncounted on the post, its author's profile and its parent, in one transaction (decision D6), and readers no
 * longer see it, or see the "removed" placeholder while it still has visible replies (decision D28). Hiding is not
 * an edit, so `updated_at` stays (decision D52). Both actions are idempotent. The comment records who made it
 * invisible, and only a moderator's hide can be undone: an author's deletion stays (decision D77). Afterwards the
 * post's cached thread and the author's cached profile lists are invalidated (decision D70), as an owner's delete
 * does.
 *
 * A hide or an unhide that changed the comment is told to the extensions after the commit (DomainEvent
 * COMMENT_HIDDEN, COMMENT_UNHIDDEN, with the comment's author as target); a repeated one is not. Rejecting a pending
 * comment (hiding it) is told to nobody, since it never was public.
 *
 * Held comments (plan specs/audio-comments.md §6): an approval is the comment's first publication, so it writes what
 * the creation deferred and raises COMMENT_CREATED (HeldComments); without HeldComments wired in it is told as
 * COMMENT_UNHIDDEN. Rejecting a held audio comment deletes its recording in the same transaction (CommentAudios).
 */
final class CommentModeration
{
    /**
     * @param CommentRepository $comments Comment rows and their counters.
     * @param CacheService      $cache    Versions to bump.
     * @param DomainEvents|null $events   The extensions' domain events, on the repository's transaction; null for
     *                                    none.
     * @param HeldComments|null  $held    The publication of an approved comment; null to announce it as a show.
     * @param CommentAudios|null $audios  The recordings a rejection deletes; null when audio is not built.
     */
    public function __construct(
        private CommentRepository $comments,
        private CacheService $cache,
        private ?DomainEvents $events = null,
        private ?HeldComments $held = null,
        private ?CommentAudios $audios = null
    ) {
    }

    /**
     * Hides the comment; nothing changes when it is already hidden (or deleted by its owner).
     *
     * @throws RowNotFound When the comment disappeared meanwhile.
     * @throws DatabaseError
     */
    public function hide(CommentRecord $comment): CommentRecord
    {
        $hidden = $this->comments->hide(
            $comment->id,
            fn (CommentRecord $changed) => $this->raise(DomainEvent::COMMENT_HIDDEN, $changed),
            null === $this->audios ? null : function (CommentRecord $rejected): void {
                if ($rejected->hasAudio) {
                    $this->audios?->discard($rejected->id);
                }
            }
        );
        $this->invalidate($comment);

        return $hidden;
    }

    /**
     * Shows again a comment a moderator hid; nothing changes when it is visible. A comment its author deleted is
     * never shown again from the admin (decision D77).
     *
     * @throws RowNotFound     When the comment disappeared meanwhile.
     * @throws DeletedByAuthor When its author deleted it; nothing changed.
     * @throws PendingApproval When it waits for approval (approve it instead); nothing changed.
     * @throws DatabaseError
     */
    public function unhide(CommentRecord $comment): CommentRecord
    {
        $shown = $this->comments->unhide(
            $comment->id,
            fn (CommentRecord $changed) => $this->raise(DomainEvent::COMMENT_UNHIDDEN, $changed)
        );
        $this->invalidate($comment);

        return $shown;
    }

    /**
     * Approves a pending comment; nothing changes when it is visible already.
     *
     * @throws RowNotFound     When the comment disappeared meanwhile.
     * @throws DeletedByAuthor When its author deleted it; nothing changed.
     * @throws NotPending      When a moderator hid it (show it instead); nothing changed.
     * @throws DatabaseError
     */
    public function approve(CommentRecord $comment): CommentRecord
    {
        $approved = $this->comments->approve(
            $comment->id,
            function (CommentRecord $changed): void {
                if (null === $this->held) {
                    $this->raise(DomainEvent::COMMENT_UNHIDDEN, $changed);

                    return;
                }
                $this->held->publish($changed);
            }
        );
        $this->invalidate($comment);

        return $approved;
    }

    /**
     * COMMENT_HIDDEN or COMMENT_UNHIDDEN for a comment whose visibility changed; its author is read when the event
     * is delivered.
     */
    private function raise(string $type, CommentRecord $comment): void
    {
        $this->events?->raise($type, fn (string $id, string $at): DomainEvent => new DomainEvent(
            $id,
            $type,
            $at,
            target: $this->events?->member($comment->profileId),
            postId: $comment->post,
            entity: $comment->entity,
            commentId: $comment->id,
            parentId: $comment->parent
        ));
    }

    /**
     * Bumps the post's thread, the author's profile and the blocks' site-wide lists, the reads a comment's visibility
     * changes.
     */
    private function invalidate(CommentRecord $comment): void
    {
        $this->cache->bump(CacheService::post($comment->post));
        $this->cache->bump(CacheService::profile($comment->profileId));
        $this->cache->bump(CacheService::blocks());
    }
}
