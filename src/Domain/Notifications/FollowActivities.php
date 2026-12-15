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
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * The activity rows and e-mails of follows (decision D89; specs/public-api.md §6, "How rows are produced";
 * specs/services.md §15.4): `follower` to the followed member, `follower-request` to the member asked, and
 * `follow-approval` to the requester whose request was approved, the approver being the actor.
 *
 * Each row is about the recipient's profile: `target` is the recipient (`profile`, their `_id`, their handle as the
 * preview, their `author`) and `references.profileId` their `_id`, as the original wrote them. The recipient's
 * "new followers" setting (`notifications.newFollowers`) decides both the row and the e-mail; the e-mail also needs
 * e-mail notifications on (NotificationEmails).
 *
 * One notification of each type per actor and recipient a day: following, unfollowing and following again (or
 * asking, cancelling and asking again) notifies once, so nobody can flood another member's feed and mailbox. For
 * the same reason a cancelled request keeps its `follower-request` row, as in the original (the porting notes
 * suggested deleting it); the target's pending list no longer shows the request.
 */
final class FollowActivities
{
    /**
     * Characters of a preview kept before `...` (`targetPreview.substring(0, 50) + '...'`).
     */
    private const PREVIEW_LENGTH = 50;

    /**
     * Milliseconds during which an actor's notification of one type to one recipient is not repeated: a day.
     */
    private const QUIET_MS = 86_400_000;

    /**
     * @param ActivityRepository $activities Activity rows.
     * @param NotificationEmails $emails     The e-mails of the notifications.
     * @param ObjectIdGenerator  $ids        Row ids.
     * @param Clock              $clock      Row dates.
     * @param PushNotifications|null $push   The Web Push notifications of the same events (D141); null for none.
     */
    public function __construct(
        private ActivityRepository $activities,
        private NotificationEmails $emails,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        private ?PushNotifications $push = null
    ) {
    }

    /**
     * `actor` now follows `followed`.
     *
     * @throws DatabaseError
     */
    public function followed(ProfileRecord $actor, ProfileRecord $followed): void
    {
        $this->notify($actor, $followed, 'follower', NotificationEmails::FOLLOWER);
    }

    /**
     * `actor` asked to follow `target`.
     *
     * @throws DatabaseError
     */
    public function requested(ProfileRecord $actor, ProfileRecord $target): void
    {
        $this->notify($actor, $target, 'follower-request', NotificationEmails::FOLLOW_REQUEST);
    }

    /**
     * `approver` approved the request of `requester`.
     *
     * @throws DatabaseError
     */
    public function approved(ProfileRecord $approver, ProfileRecord $requester): void
    {
        $this->notify($approver, $requester, 'follow-approval', NotificationEmails::FOLLOW_APPROVED);
    }

    /**
     * The row and the e-mail to `recipient`, when they want follow notifications.
     *
     * @param string $action `action_type`.
     * @param string $kind   The e-mail's kind.
     * @throws DatabaseError
     */
    private function notify(ProfileRecord $actor, ProfileRecord $recipient, string $action, string $kind): void
    {
        $settings = $recipient->settings;
        if ($recipient->id === $actor->id || $recipient->isDeleted || !$settings->notificationsNewFollowers) {
            return;
        }
        $now = $this->clock->milliseconds();
        $quietFrom = SqlDateTime::fromMilliseconds($now - self::QUIET_MS);
        if ($this->activities->sentSince($actor->id, $recipient->id, $action, $quietFrom)) {
            return;
        }
        $this->activities->insert(new ActivityRecord(
            id: $this->ids->generate(),
            author: $actor->author,
            targetProfileId: $recipient->id,
            profileId: $actor->id,
            authorUsername: $actor->name,
            actionType: $action,
            createdAt: SqlDateTime::fromMilliseconds($now),
            picture: $actor->picture,
            targetType: 'profile',
            targetId: $recipient->id,
            targetPreview: self::preview($recipient->name),
            targetAuthor: $recipient->author,
            referencesProfileId: $recipient->id
        ));
        $this->emails->queueFollow($kind, $recipient, $actor);
        $this->push?->queueFollow($kind, $recipient, $actor);
    }

    /**
     * The preview: up to 50 characters, then `...` when the text was longer.
     */
    private static function preview(string $text): string
    {
        return mb_strlen($text) > self::PREVIEW_LENGTH ? mb_substr($text, 0, self::PREVIEW_LENGTH) . '...' : $text;
    }
}
