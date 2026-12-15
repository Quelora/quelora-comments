<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Events;

use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Extensions\Gamification\ActionType;

/**
 * What a core domain event is worth to the gamification engine (specs/gamification.md §4.1): the queue rows it
 * records, one per member and action type, without reading anything.
 *
 * - A comment created: COMMENT_CREATED (top level) or REPLY_CREATED for its author, plus USER_MENTIONED when it
 *   mentions another member. The owner's delete and a moderator's hide revoke both; an unhide grants the comment or
 *   reply again (the event carries no mentions, so the mention reward is not restored).
 * - A like given: LIKE_RECEIVED for the liked comment's author (not for a post, which has no author, nor for one's
 *   own comment) and LIKE_GIVEN for the liker (not on one's own comment); its removal revokes both. The subject is
 *   the like row, whose id is the same in both directions.
 * - A share and a bookmark: POST_SHARED and POST_BOOKMARKED, subject the member and the post, so only the first pays.
 *
 * A member who is banned or has no WordPress account earns nothing. A revoke is recorded for a banned member too: a
 * ban does not keep what a hidden comment earned. Erasure and account deletion remove the member's gamification
 * data instead (task 7.9).
 *
 * The first row of an event takes the event's id; a second row (the mention, the liker's side) takes a digest of the
 * event id and its action type, so delivering the same event twice gives the same rows.
 */
final class EventMapper
{
    /** The domain event types the engine listens to. */
    public const TYPES = [
        DomainEvent::COMMENT_CREATED,
        DomainEvent::COMMENT_REMOVED,
        DomainEvent::COMMENT_HIDDEN,
        DomainEvent::COMMENT_UNHIDDEN,
        DomainEvent::LIKE_ADDED,
        DomainEvent::LIKE_REMOVED,
        DomainEvent::POST_SHARED,
        DomainEvent::POST_BOOKMARKED,
    ];

    /**
     * The queue rows of one domain event, in order.
     *
     * @return list<QueuedEvent>
     */
    public function map(DomainEvent $event): array
    {
        $rows = match ($event->type) {
            DomainEvent::COMMENT_CREATED => $this->commentCreated($event),
            DomainEvent::COMMENT_REMOVED => $this->commentGone($event, $event->actor),
            DomainEvent::COMMENT_HIDDEN => $this->commentGone($event, $event->target),
            DomainEvent::COMMENT_UNHIDDEN => $this->commentShown($event),
            DomainEvent::LIKE_ADDED => $this->like($event, QueuedEvent::GRANT),
            DomainEvent::LIKE_REMOVED => $this->like($event, QueuedEvent::REVOKE),
            DomainEvent::POST_SHARED => $this->postAction($event, ActionType::POST_SHARED),
            DomainEvent::POST_BOOKMARKED => $this->postAction($event, ActionType::POST_BOOKMARKED),
            default => [],
        };

        $queued = [];
        foreach ($rows as $index => [$actionType, $kind, $member, $subject, $reference]) {
            $queued[] = new QueuedEvent(
                0 === $index ? $event->id : substr(hash('sha256', $event->id . '|' . $actionType), 0, 24),
                $actionType,
                $kind,
                $member->profileId,
                QueuedEvent::subjectKey($actionType, $subject),
                $reference,
                $event->occurredAt
            );
        }

        return $queued;
    }

    /**
     * @return list<array{string, string, EventMember, string, string|null}>
     */
    private function commentCreated(DomainEvent $event): array
    {
        $author = $event->actor;
        $comment = $event->commentId;
        if (null === $comment || !self::earns($author)) {
            return [];
        }
        $rows = [[self::commentType($event), QueuedEvent::GRANT, $author, $comment, $comment]];
        if ([] !== $event->mentionedProfileIds) {
            $rows[] = [ActionType::USER_MENTIONED, QueuedEvent::GRANT, $author, $comment, $comment];
        }

        return $rows;
    }

    /**
     * @return list<array{string, string, EventMember, string, string|null}>
     */
    private function commentGone(DomainEvent $event, ?EventMember $author): array
    {
        $comment = $event->commentId;
        if (null === $comment || !self::loses($author)) {
            return [];
        }

        return [
            [self::commentType($event), QueuedEvent::REVOKE, $author, $comment, $comment],
            [ActionType::USER_MENTIONED, QueuedEvent::REVOKE, $author, $comment, $comment],
        ];
    }

    /**
     * @return list<array{string, string, EventMember, string, string|null}>
     */
    private function commentShown(DomainEvent $event): array
    {
        $author = $event->target;
        $comment = $event->commentId;
        if (null === $comment || !self::earns($author)) {
            return [];
        }

        return [[self::commentType($event), QueuedEvent::GRANT, $author, $comment, $comment]];
    }

    /**
     * @return list<array{string, string, EventMember, string, string|null}>
     */
    private function like(DomainEvent $event, string $kind): array
    {
        $liker = $event->actor;
        $likeId = $event->likeId;
        if (null === $likeId || null === $liker) {
            return [];
        }
        $author = 'comment' === $event->likeTargetType ? $event->target : null;
        $own = null !== $author && $author->profileId === $liker->profileId;
        $rows = [];
        if (null !== $author && !$own && self::counts($author, $kind)) {
            $rows[] = [ActionType::LIKE_RECEIVED, $kind, $author, $likeId, $event->likeTargetId];
        }
        if (!$own && self::counts($liker, $kind)) {
            $rows[] = [ActionType::LIKE_GIVEN, $kind, $liker, $likeId, $event->likeTargetId];
        }

        return $rows;
    }

    /**
     * @return list<array{string, string, EventMember, string, string|null}>
     */
    private function postAction(DomainEvent $event, string $actionType): array
    {
        $member = $event->actor;
        $post = $event->postId;
        if (null === $post || !self::earns($member)) {
            return [];
        }

        return [[$actionType, QueuedEvent::GRANT, $member, $member->profileId . ':' . $post, $post]];
    }

    /**
     * COMMENT_CREATED for a top-level comment, REPLY_CREATED for a reply.
     */
    private static function commentType(DomainEvent $event): string
    {
        return null === $event->parentId ? ActionType::COMMENT_CREATED : ActionType::REPLY_CREATED;
    }

    /**
     * Whether a row of this kind is recorded for the member.
     */
    private static function counts(?EventMember $member, string $kind): bool
    {
        return QueuedEvent::GRANT === $kind ? self::earns($member) : self::loses($member);
    }

    /**
     * Whether the member may earn: a member with a WordPress account who is not banned.
     *
     * @phpstan-assert-if-true EventMember $member
     */
    private static function earns(?EventMember $member): bool
    {
        return null !== $member && !$member->banned && null !== $member->wpUserId;
    }

    /**
     * Whether the member may lose what they earned: banned or not, while the account exists.
     *
     * @phpstan-assert-if-true EventMember $member
     */
    private static function loses(?EventMember $member): bool
    {
        return null !== $member && null !== $member->wpUserId;
    }
}
