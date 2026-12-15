<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications;

use Quelora\Comments\Domain\Notifications\Email\NotificationEmails;
use Quelora\Comments\Domain\Notifications\Push\PushNotifications;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * The activity rows of comments, replies and comment likes (decision D7; specs/data-model.md §8.3,
 * specs/services.md §14.3). The original lost them to a queue defect; here they are inserted in the transaction of
 * the write that causes them, and feed `GET /profile/following/activities`.
 *
 * Besides the original's events: the post's author hears of every top-level comment (decision D67), and every
 * member mentioned with `@name` gets a `mention` (decision D7), unless already notified of the same comment.
 *
 * Replies, mentions and comments on one's post are also e-mailed to their recipient (NotificationEmails, which
 * queues them in the same transaction) and sent as Web Push when they asked for it (PushNotifications, D141); likes
 * are not (docs/product.md: e-mails for replies and mentions).
 *
 * A row addressed to another member follows that member's notification settings, as the widget's switches promise
 * (the plan's `docs/widget-dead-actions.md` §8, decision 7): no `like` row while "Notify likes"
 * (`notifications.postLikes`) is off, no `reply`, `comment` or `mention` row while "Notify replies"
 * (`notifications.comments`) is off. The actor's own `comment` row is always stored: it is what their followers see.
 */
final class CommentActivities
{
    /**
     * Characters of a preview kept before `...` (`targetPreview.substring(0, 50) + '...'`).
     */
    private const PREVIEW_LENGTH = 50;

    /**
     * @param ActivityRepository $activities Activity rows.
     * @param Recipients         $recipients Who is notified.
     * @param NotificationEmails $emails     The e-mails of the notifications.
     * @param ObjectIdGenerator  $ids        Row ids.
     * @param Clock              $clock      Row dates.
     * @param PushNotifications|null $push   The Web Push notifications of the same events (D141); null for none.
     */
    public function __construct(
        private ActivityRepository $activities,
        private Recipients $recipients,
        private NotificationEmails $emails,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        private ?PushNotifications $push = null
    ) {
    }

    /**
     * A new top-level comment: the actor's own `comment` row (what their followers see; `target.id` is the actor's
     * profile, an original quirk), the post author's (D67) and the mentions.
     *
     * @return list<string> The profile ids the text mentions (Recipients::mentioned()), notified or not.
     * @throws DatabaseError
     * @throws DuplicateRow
     */
    public function commented(ProfileRecord $actor, PostRecord $post, CommentRecord $comment): array
    {
        $references = ['entity' => $post->entity, 'commentId' => $comment->id, 'replyId' => null];
        $this->insert($actor, 'comment', $actor, 'post', (string) $post->title, $references);
        $notified = [];
        $author = $this->recipients->postAuthor($post, $actor);
        if (null !== $author) {
            $this->insert($actor, 'comment', $author, 'post', (string) $post->title, $references);
            $this->emails->queue(NotificationEmails::COMMENT, $author, $actor, $comment);
            $this->push?->queue(NotificationEmails::COMMENT, $author, $actor, $comment);
            $notified[] = $author->id;
        }
        return $this->mentions($actor, $comment, $references, $notified);
    }

    /**
     * A new reply: a `reply` row for the parent's author, and the mentions.
     *
     * @return list<string> The profile ids the text mentions (Recipients::mentioned()), notified or not.
     * @throws DatabaseError
     */
    public function replied(ProfileRecord $actor, CommentRecord $parent, CommentRecord $reply): array
    {
        $references = ['entity' => $reply->entity, 'commentId' => $parent->id, 'replyId' => $reply->id];
        $notified = [];
        $author = $this->recipients->author($parent->profileId, $actor);
        if (null !== $author) {
            $this->insert($actor, 'reply', $author, 'reply', $parent->text, $references);
            $this->emails->queue(NotificationEmails::REPLY, $author, $actor, $reply);
            $this->push?->queue(NotificationEmails::REPLY, $author, $actor, $reply);
            $notified[] = $author->id;
        }
        return $this->mentions($actor, $reply, $references, $notified);
    }

    /**
     * A like on someone's comment: a `like` row for its author. For a top-level comment `root` is its own id, so
     * `commentId` and `replyId` are both that id, as in the original.
     *
     * @throws DatabaseError
     */
    public function liked(ProfileRecord $actor, CommentRecord $comment): void
    {
        $author = $this->recipients->author($comment->profileId, $actor);
        if (null === $author) {
            return;
        }
        $this->insert($actor, 'like', $author, 'like', $comment->text, [
            'entity' => $comment->entity,
            'commentId' => $comment->root ?? $comment->id,
            'replyId' => null !== $comment->root ? $comment->id : null,
        ]);
    }

    /**
     * A `mention` row for each member the text mentions, with the comment's own references, unless already notified
     * of the comment in another way.
     *
     * @param array{entity: string, commentId: string, replyId: string|null} $references
     * @param list<string>                                                   $notified Already notified profile ids.
     * @return list<string> Every mentioned profile id, the already notified included (the comment's domain event).
     * @throws DatabaseError
     */
    private function mentions(ProfileRecord $actor, CommentRecord $comment, array $references, array $notified): array
    {
        $ids = [];
        foreach ($this->recipients->mentioned($comment->text, $actor, []) as $mentioned) {
            $ids[] = $mentioned->id;
            if (in_array($mentioned->id, $notified, true)) {
                continue;
            }
            $this->insert($actor, 'mention', $mentioned, 'comment', $comment->text, $references);
            $this->emails->queue(NotificationEmails::MENTION, $mentioned, $actor, $comment);
            $this->push?->queue(NotificationEmails::MENTION, $mentioned, $actor, $comment);
        }

        return $ids;
    }

    /**
     * One row in the shape of specs/data-model.md §8.3: the recipient is the row's owner and its target.
     *
     * @param string                                                         $action     `action_type`.
     * @param string                                                         $targetType `target.type`.
     * @param array{entity: string, commentId: string, replyId: string|null} $references
     * @throws DatabaseError
     */
    private function insert(
        ProfileRecord $actor,
        string $action,
        ProfileRecord $recipient,
        string $targetType,
        string $preview,
        array $references
    ): void {
        if ($recipient->id !== $actor->id && !self::wanted($recipient, $action)) {
            return;
        }
        $this->activities->insert(new ActivityRecord(
            id: $this->ids->generate(),
            author: $actor->author,
            targetProfileId: $recipient->id,
            profileId: $actor->id,
            authorUsername: $actor->name,
            actionType: $action,
            createdAt: SqlDateTime::fromMilliseconds($this->clock->milliseconds()),
            picture: $actor->picture,
            targetType: $targetType,
            targetId: $recipient->id,
            targetPreview: self::preview($preview),
            targetAuthor: $recipient->author,
            referencesReplyId: $references['replyId'],
            referencesCommentId: $references['commentId'],
            referencesEntity: $references['entity']
        ));
    }

    /**
     * Whether the recipient's settings accept an in-app notification of this kind.
     */
    private static function wanted(ProfileRecord $recipient, string $action): bool
    {
        return 'like' === $action
            ? $recipient->settings->notificationsPostLikes
            : $recipient->settings->notificationsComments;
    }

    /**
     * The preview: up to 50 characters, then `...` when the text was longer.
     */
    private static function preview(string $text): string
    {
        return mb_strlen($text) > self::PREVIEW_LENGTH ? mb_substr($text, 0, self::PREVIEW_LENGTH) . '...' : $text;
    }
}
