<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Push;

use Closure;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmails;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;

/**
 * Queues the Web Push notifications of a comment write or a follow (decision D141), beside their e-mails
 * (NotificationEmails): the same kinds, the same recipients, chosen by CommentActivities and FollowActivities, and
 * the same per-type preferences. The request stores one job with ids; PushNotificationJob renders the message and
 * sends it to the member's subscriptions from the queue.
 *
 * A job is queued only while push is on (Settings → Push notifications), in local mode (in cloud mode Quelora Cloud
 * handles push), for a member who turned push on in the widget (`settings.notifications.push`, off until they do)
 * and wants the kind (`notifications.comments` for comments, replies and mentions, `notifications.newFollowers` for
 * follows), and who has at least one subscription.
 */
final class PushNotifications
{
    /** @var Closure(): bool */
    private Closure $enabled;

    /**
     * @param JobQueue                   $queue         The job queue.
     * @param PushSubscriptionRepository $subscriptions The members' subscriptions.
     * @param Closure(): bool            $enabled       Whether push is on and the site is in local mode.
     */
    public function __construct(
        private JobQueue $queue,
        private PushSubscriptionRepository $subscriptions,
        Closure $enabled
    ) {
        $this->enabled = $enabled;
    }

    /**
     * Queues the notification about `$comment` to `$recipient`, when they want it.
     *
     * @param string $kind One of NotificationEmails::KINDS.
     * @throws DatabaseError
     */
    public function queue(string $kind, ProfileRecord $recipient, ProfileRecord $actor, CommentRecord $comment): void
    {
        $this->enqueue($kind, $recipient, ['actor' => $actor->id, 'comment' => $comment->id]);
    }

    /**
     * Queues the notification about a follow, a follow request or its approval, when the recipient wants it.
     *
     * @param string $kind One of NotificationEmails::FOLLOW_KINDS.
     * @throws DatabaseError
     */
    public function queueFollow(string $kind, ProfileRecord $recipient, ProfileRecord $actor): void
    {
        $this->enqueue($kind, $recipient, ['actor' => $actor->id]);
    }

    /**
     * Whether the member accepts push notifications of this kind.
     */
    public static function wanted(ProfileRecord $recipient, string $kind): bool
    {
        $settings = $recipient->settings;

        return !$recipient->isDeleted
            && null !== $recipient->wpUserId
            && $settings->notificationsPush
            && (in_array($kind, NotificationEmails::FOLLOW_KINDS, true)
                ? $settings->notificationsNewFollowers
                : $settings->notificationsComments);
    }

    /**
     * @param array<string, string> $ids
     * @throws DatabaseError
     */
    private function enqueue(string $kind, ProfileRecord $recipient, array $ids): void
    {
        if (
            !self::wanted($recipient, $kind) || !($this->enabled)()
            || 0 === $this->subscriptions->countForProfile($recipient->id)
        ) {
            return;
        }
        $this->queue->enqueue(PushNotificationJob::TYPE, ['kind' => $kind, 'recipient' => $recipient->id] + $ids);
    }
}
