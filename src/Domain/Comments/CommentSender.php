<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Comments;

/**
 * Who sends a new comment, reply or edit, and from where: what WordPress's disallowed keys and a spam filter compare
 * with the text, as WordPress does for its own comments. An edit's sender is the comment's author, the only one who
 * can edit it, from the edit request.
 *
 * @immutable
 */
final class CommentSender
{
    /**
     * @param int    $userId    The writer's WordPress user id.
     * @param string $ip        The client address the rate limits counted; empty when the server gives none.
     * @param string $userAgent The request's `User-Agent` header; empty when absent.
     * @param string $referrer  The request's `Referer` header; empty when absent.
     */
    public function __construct(
        public int $userId,
        public string $ip,
        public string $userAgent,
        public string $referrer
    ) {
    }
}
