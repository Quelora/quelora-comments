<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

use Quelora\Comments\Domain\Comments\Audio\AudioClip;
use Quelora\Comments\Domain\Comments\Audio\CommentAudios;
use Quelora\Comments\Domain\Notifications\CommentActivities;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\TranslationRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Stores what the comment routes accepted: new comments and replies, edits and owner deletes (specs/services.md
 * §8.1-§8.4, specs/data-model.md §5.3). The caller has run the pipeline and the ownership checks.
 *
 * Each write, its counters and its activity rows form one transaction, so counters always match the rows
 * (decision D6); afterwards the post's cached reads and the author's profile are invalidated (decision D70). An edit
 * or a delete also clears the comment's stored translations (decision D83; the original kept stale ones).
 *
 * A new comment or reply and an owner's delete are told to the extensions after the commit (DomainEvent
 * COMMENT_CREATED with the mentioned profiles, COMMENT_REMOVED); edits are not.
 *
 * An audio comment (plan specs/audio-comments.md §6) is stored held for a moderator, with its recording, and without
 * what publication causes: no activity row, e-mail or push and no COMMENT_CREATED until a moderator approves it
 * (announce(), called by HeldComments). Its author's delete also deletes the recording (§9).
 */
final class CommentWrites
{
    /**
     * @param CommentRepository     $comments     Comment rows and their counters.
     * @param CommentActivities     $activities   Activity rows.
     * @param TranslationRepository $translations Stored translations of comments.
     * @param Transaction           $transaction  One transaction per write.
     * @param CacheService          $cache        Versions to bump.
     * @param ObjectIdGenerator     $ids          Comment ids.
     * @param Clock                 $clock        Creation dates.
     * @param DomainEvents|null     $events       The extensions' domain events, on the same transaction; null for
     *                                            none.
     * @param CommentAudios|null    $audios       The recordings of audio comments; null when they are not built.
     */
    public function __construct(
        private CommentRepository $comments,
        private CommentActivities $activities,
        private TranslationRepository $translations,
        private Transaction $transaction,
        private CacheService $cache,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        private ?DomainEvents $events = null,
        private ?CommentAudios $audios = null
    ) {
    }

    /**
     * Stores a top-level comment, or a reply when `$parent` is given, with its counters and activities.
     *
     * The trust snapshot and the initial hot score come from the author's trust (`getTrustSnapshot`: level, stored
     * as `level || 0`, and score).
     *
     * With a recording the comment is held (`hidden_by` pending, uncounted, `hasAudio`) and stored with it; its
     * activities and COMMENT_CREATED wait for the approval.
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    public function create(
        ProfileRecord $author,
        CommentDraft $draft,
        ?CommentRecord $parent,
        ?AudioClip $audio = null
    ): CommentRecord {
        // The hold never depends on the wiring: a recording always makes the comment wait for a moderator.
        $held = null !== $audio;
        $id = $this->ids->generate();
        $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
        $comment = new CommentRecord(
            id: $id,
            post: $draft->post->id,
            entity: $draft->post->entity,
            profileId: $author->id,
            author: $author->author,
            text: $draft->text,
            createdAt: $now,
            updatedAt: $now,
            parent: $parent?->id,
            // A reply joins its parent's thread: the parent's `root` as stored (legacy rows may hold none).
            root: null === $parent ? $id : $parent->root,
            language: $draft->language,
            trustSnapshotLevel: max(0, $author->trustLevel),
            trustSnapshotInitialScore: $author->trustScore,
            rankingScore: HotScore::initial($author->trustScore),
            toxicityScore: $draft->toxicityScore(),
            toxicityScores: $draft->toxicityScores,
            visible: !$held,
            hasAudio: $held,
            hiddenBy: $held ? CommentRecord::HIDDEN_PENDING : null
        );
        $this->transaction->run(function () use ($author, $draft, $parent, $comment, $audio): void {
            $this->comments->insert($comment);
            // Held for a moderator (stage 11.3): announced when approved (HeldComments), never before.
            if (null !== $audio) {
                $this->audios?->store($comment->id, $audio);

                return;
            }
            $this->announce($author, $draft->post, $parent, $comment);
        });
        $this->invalidate($comment);

        return $comment;
    }

    /**
     * How many of the member's audio comments wait for a moderator; 0 when audio comments are not built.
     *
     * @throws DatabaseError
     */
    public function heldRecordings(string $profileId): int
    {
        return null === $this->audios ? 0 : $this->audios->heldOf($profileId);
    }

    /**
     * What a comment's publication causes, inside the caller's transaction: its activity rows (with their e-mails
     * and push) and COMMENT_CREATED with the mentioned profiles. At creation for a text comment; at the approval of
     * a held one (HeldComments).
     *
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    public function announce(
        ProfileRecord $author,
        PostRecord $post,
        ?CommentRecord $parent,
        CommentRecord $comment
    ): void {
        $mentioned = null === $parent
            ? $this->activities->commented($author, $post, $comment)
            : $this->activities->replied($author, $parent, $comment);
        $this->events?->raise(
            DomainEvent::COMMENT_CREATED,
            fn (string $id, string $at): DomainEvent => new DomainEvent(
                $id,
                DomainEvent::COMMENT_CREATED,
                $at,
                actor: EventMember::of($author),
                target: null === $parent ? null : $this->member($parent->profileId, $author),
                postId: $comment->post,
                entity: $comment->entity,
                commentId: $comment->id,
                parentId: $comment->parent,
                mentionedProfileIds: $mentioned
            )
        );
    }

    /**
     * Replaces the text, language and toxicity scores of a comment; `updated_at` becomes now, the hot score is not
     * touched.
     *
     * @throws DatabaseError
     * @throws RowNotFound When the comment disappeared meanwhile.
     */
    public function edit(CommentRecord $comment, CommentDraft $draft): CommentRecord
    {
        $edited = $this->transaction->run(function () use ($comment, $draft): ?CommentRecord {
            $edited = $this->comments->edit(
                $comment->id,
                $draft->text,
                $draft->language,
                $draft->toxicityScore(),
                $draft->toxicityScores
            );
            // The translations were of the old text.
            $this->translations->clear($comment->id);

            return $edited;
        });
        if (null === $edited) {
            throw new RowNotFound('Comment not found');
        }
        // The author's profile lists show the comment's text.
        $this->invalidate($comment);

        return $edited;
    }

    /**
     * The owner's delete: the comment stops being visible and is uncounted everywhere (decision D6). A comment that
     * still has visible replies stays in the thread as a placeholder (decision D28; see CommentPresenter).
     *
     * @throws DatabaseError
     * @throws RowNotFound When the comment disappeared meanwhile.
     */
    public function delete(CommentRecord $comment): CommentRecord
    {
        $deleted = $this->transaction->run(function () use ($comment): CommentRecord {
            $deleted = $this->comments->deleteByOwner(
                $comment->id,
                fn (CommentRecord $removed) => $this->removed($removed)
            );
            $this->translations->clear($comment->id);
            // The author removes their voice with the comment (plan specs/audio-comments.md §9).
            if ($comment->hasAudio && null !== $this->audios) {
                $this->audios->discard($comment->id);
                $deleted = $this->comments->findById($comment->id) ?? $deleted;
            }

            return $deleted;
        });
        $this->invalidate($comment);

        return $deleted;
    }

    /**
     * COMMENT_REMOVED, raised when the owner's delete changed the comment (not when it was already invisible).
     */
    private function removed(CommentRecord $comment): void
    {
        $this->events?->raise(
            DomainEvent::COMMENT_REMOVED,
            fn (string $id, string $at): DomainEvent => new DomainEvent(
                $id,
                DomainEvent::COMMENT_REMOVED,
                $at,
                actor: $this->events?->member($comment->profileId),
                postId: $comment->post,
                entity: $comment->entity,
                commentId: $comment->id,
                parentId: $comment->parent
            )
        );
    }

    /**
     * A profile as an event member: the author's own row when it is theirs, else read when the event is delivered.
     *
     * @throws DatabaseError
     */
    private function member(string $profileId, ProfileRecord $author): ?EventMember
    {
        return $profileId === $author->id ? EventMember::of($author) : $this->events?->member($profileId);
    }

    /**
     * Bumps the versions the write changed: the post's thread and counters, and the author's profile (its comment
     * count and the comment list the profile shows), and the blocks' site-wide lists.
     */
    private function invalidate(CommentRecord $comment): void
    {
        $this->cache->bump(CacheService::post($comment->post));
        $this->cache->bump(CacheService::profile($comment->profileId));
        $this->cache->bump(CacheService::blocks());
    }
}
