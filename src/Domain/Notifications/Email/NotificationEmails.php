<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;

/**
 * Queues the notification e-mails of a comment write or a follow (specs/services.md §15.4; decisions D33, D67,
 * D89): the request only stores a job with ids, and NotificationEmailJob renders and sends the e-mail from the
 * queue, so a slow or failing mailer never delays or breaks the comment or the follow.
 *
 * The caller has chosen the recipient (CommentActivities, with Recipients: never the actor, nobody who blocked
 * them, one notification per member and comment; FollowActivities for follows). A member whose settings refuse the
 * e-mail gets no job; the job reads the settings again before sending, in case they changed meanwhile.
 *
 * In cloud mode Quelora Cloud sends the notification e-mails (decision D106): no job is queued, and the jobs queued
 * before the switch wait until the site is back in local mode (specs/cloud-mode.md §6.2, §6.4).
 */
final class NotificationEmails
{
    /** A reply to the recipient's comment (`comment.*` with the parent's text). */
    public const REPLY = 'reply';

    /** A new top-level comment on the recipient's post (decision D67). */
    public const COMMENT = 'comment';

    /** The recipient was mentioned with `@name` (`post_mentioned.*`, decision D7). */
    public const MENTION = 'mention';

    /** @var list<string> */
    public const KINDS = [self::REPLY, self::COMMENT, self::MENTION];

    /** A new follower (`follower.*`, decision D89). */
    public const FOLLOWER = 'follower';

    /** A request to follow the recipient (`follow_request.*`). */
    public const FOLLOW_REQUEST = 'follow_request';

    /** The recipient's request was approved (`follow_approved.*`). */
    public const FOLLOW_APPROVED = 'follow_approved';

    /**
     * The kinds about a follow, which carry no comment and follow the `newFollowers` setting.
     *
     * @var list<string>
     */
    public const FOLLOW_KINDS = [self::FOLLOWER, self::FOLLOW_REQUEST, self::FOLLOW_APPROVED];

    /** @var Closure(): bool */
    private Closure $cloudSends;

    /**
     * @param JobQueue              $queue      The job queue.
     * @param (Closure(): bool)|null $cloudSends Whether Quelora Cloud sends the e-mails (the site is in cloud mode);
     *                                          never by default.
     */
    public function __construct(private JobQueue $queue, ?Closure $cloudSends = null)
    {
        $this->cloudSends = $cloudSends ?? static fn (): bool => false;
    }

    /**
     * Queues the e-mail about `$comment` (the new comment or reply) to `$recipient`, when their settings accept it.
     *
     * @param string $kind One of KINDS.
     * @throws DatabaseError
     */
    public function queue(string $kind, ProfileRecord $recipient, ProfileRecord $actor, CommentRecord $comment): void
    {
        if (!self::wanted($recipient, $kind) || ($this->cloudSends)()) {
            return;
        }
        $this->queue->enqueue(NotificationEmailJob::TYPE, [
            'kind' => $kind,
            'recipient' => $recipient->id,
            'actor' => $actor->id,
            'comment' => $comment->id,
        ]);
    }

    /**
     * Queues the e-mail about a follow, a follow request or its approval by `$actor` to `$recipient`, when their
     * settings accept it.
     *
     * @param string $kind One of FOLLOW_KINDS.
     * @throws DatabaseError
     */
    public function queueFollow(string $kind, ProfileRecord $recipient, ProfileRecord $actor): void
    {
        if (!self::wanted($recipient, $kind) || ($this->cloudSends)()) {
            return;
        }
        $this->queue->enqueue(NotificationEmailJob::TYPE, [
            'kind' => $kind,
            'recipient' => $recipient->id,
            'actor' => $actor->id,
        ]);
    }

    /**
     * Whether the member accepts the e-mails of this kind: e-mail notifications on (`prefs.email !== false`) and
     * the kind's own notifications on, `comments` for comments, replies and mentions, `newFollowers` for follows
     * (services.md §14.2, §15.4), for a member who still has an account to write to.
     */
    public static function wanted(ProfileRecord $recipient, string $kind = self::REPLY): bool
    {
        $settings = $recipient->settings;

        return !$recipient->isDeleted
            && null !== $recipient->wpUserId
            && $settings->notificationsEmail
            && (in_array($kind, self::FOLLOW_KINDS, true)
                ? $settings->notificationsNewFollowers
                : $settings->notificationsComments);
    }
}
