<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

/**
 * A native WordPress comment as the importer reads it from `wp_comments`. Author e-mail, URL, IP address and user
 * agent are never read: the import does not copy them (stage 4.8, privacy).
 *
 * @immutable
 */
final class NativeComment
{
    /** `comment_approved` of an approved comment. */
    public const APPROVED = '1';

    /** `comment_type` values of a comment (WordPress before 5.5 stored an empty type); pingbacks and the rest are not. */
    public const TYPES = ['comment', ''];

    /**
     * @param int    $id        `comment_ID`.
     * @param int    $postId    `comment_post_ID`.
     * @param int    $parentId  `comment_parent`; 0 for a top-level comment.
     * @param int    $userId    `user_id`; 0 for a guest.
     * @param string $content   `comment_content`, as WordPress stored it (filtered HTML).
     * @param string $approved  `comment_approved`: `1`, `0`, `spam`, `trash` or `post-trashed`.
     * @param string $type      `comment_type`.
     * @param int    $createdMs Creation time, epoch milliseconds (UTC).
     */
    public function __construct(
        public int $id,
        public int $postId,
        public int $parentId,
        public int $userId,
        public string $content,
        public string $approved,
        public string $type,
        public int $createdMs
    ) {
    }

    /**
     * Whether the importer takes the comment: approved, and a comment rather than a pingback, trackback or another
     * plugin's type.
     */
    public function importable(): bool
    {
        return self::APPROVED === $this->approved && in_array($this->type, self::TYPES, true);
    }
}
