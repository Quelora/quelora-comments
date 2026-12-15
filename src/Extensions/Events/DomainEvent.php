<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Events;

/**
 * Something a member or a moderator did, told to the enabled extensions once its write is committed
 * (specs/gamification.md §11.1 item 2). DomainEvents delivers it; an extension listens through ExtensionHooks::on().
 *
 * Every event has its own `id` (24 hexadecimal characters, unique like any ObjectId), so a listener that records it
 * can make a second delivery harmless, and `occurredAt`, the time it was delivered, right after the commit. The other
 * fields depend on the type:
 *
 * - COMMENT_CREATED (a comment or a reply): actor its author; target a reply's parent author, else null; post,
 *   entity, comment, parent (null for a top-level comment) and the mentioned profile ids.
 * - COMMENT_REMOVED (by its owner): actor its author; post, entity, comment, parent.
 * - COMMENT_HIDDEN, COMMENT_UNHIDDEN (by a moderator, a WordPress user): no actor; target its author; post, entity,
 *   comment, parent.
 * - LIKE_ADDED, LIKE_REMOVED: actor the liker; target the liked comment's author (null for a post); the like row id,
 *   the like's target type and id, post, entity, and for a comment its id and parent.
 * - POST_SHARED, POST_BOOKMARKED (a bookmark added, not removed): actor the member; post, entity.
 * - PROFILE_ERASED (the personal data eraser anonymized it, decision D85): no actor; target the profile.
 * - ACCOUNT_DELETED (its WordPress account was deleted, decision D107): no actor; target the profile.
 *
 * Edits, follows and blocks raise nothing (no listener needs them yet). A hide or unhide that changes nothing, a
 * like that a concurrent request already stored, and a repeated erasure raise nothing either.
 *
 * @immutable
 */
final class DomainEvent
{
    /** A comment or a reply was created. */
    public const COMMENT_CREATED = 'comment.created';

    /** Its author deleted a comment or a reply. */
    public const COMMENT_REMOVED = 'comment.removed';

    /** A moderator hid a comment or a reply. */
    public const COMMENT_HIDDEN = 'comment.hidden';

    /** A moderator showed again a comment or a reply they had hidden (decision D77). */
    public const COMMENT_UNHIDDEN = 'comment.unhidden';

    /** A member liked a post or a comment. */
    public const LIKE_ADDED = 'like.added';

    /** A member removed their like of a post or a comment. */
    public const LIKE_REMOVED = 'like.removed';

    /** A member shared a post (every share). */
    public const POST_SHARED = 'post.shared';

    /** A member bookmarked a post (not when they remove the bookmark). */
    public const POST_BOOKMARKED = 'post.bookmarked';

    /** The personal data eraser anonymized a profile (decision D85). */
    public const PROFILE_ERASED = 'profile.erased';

    /** The WordPress account of a profile was deleted (decision D107). */
    public const ACCOUNT_DELETED = 'account.deleted';

    /** Every type. */
    public const TYPES = [
        self::COMMENT_CREATED,
        self::COMMENT_REMOVED,
        self::COMMENT_HIDDEN,
        self::COMMENT_UNHIDDEN,
        self::LIKE_ADDED,
        self::LIKE_REMOVED,
        self::POST_SHARED,
        self::POST_BOOKMARKED,
        self::PROFILE_ERASED,
        self::ACCOUNT_DELETED,
    ];

    /**
     * @param string           $id                  24 hexadecimal characters, unique per event.
     * @param string           $type                One of TYPES.
     * @param string           $occurredAt          When it was delivered, after the commit: `datetime(3)` UTC as
     *                                              the tables store dates (`2026-12-09 10:00:00.000`).
     * @param EventMember|null $actor               Who acted, when a member did.
     * @param EventMember|null $target              The member the action is about, when another one.
     * @param string|null      $postId              The post `_id`.
     * @param string|null      $entity              The post's entity.
     * @param string|null      $commentId           The comment or reply `_id`.
     * @param string|null      $parentId            A reply's parent `_id`; null for a top-level comment.
     * @param list<string>     $mentionedProfileIds The members a new comment mentions with `@name` who could hear of
     *                                              it (not its author, not a deleted profile, not one who blocked
     *                                              the author), in the order of the text.
     * @param string|null      $likeId              The like row `_id` (`quelora_profile_likes`).
     * @param string|null      $likeTargetType      `post` or `comment`.
     * @param string|null      $likeTargetId        The liked post or comment `_id`.
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $occurredAt,
        public ?EventMember $actor = null,
        public ?EventMember $target = null,
        public ?string $postId = null,
        public ?string $entity = null,
        public ?string $commentId = null,
        public ?string $parentId = null,
        public array $mentionedProfileIds = [],
        public ?string $likeId = null,
        public ?string $likeTargetType = null,
        public ?string $likeTargetId = null
    ) {
    }
}
