<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Closure;
use Quelora\Comments\Domain\Comments\CommentSender;

/**
 * WordPress's Disallowed Comment Keys (Settings → Discussion) on new comments, replies and edits (decision D82), as
 * WordPress applies them to its native comments (`wp_check_comment_data()`):
 *
 * - the site's moderators (`moderate_comments`) and the author of the commented post are not checked ("The author
 *   and the admins get respect");
 * - anyone else's comment is matched by `wp_check_comment_disallowed_list()` itself, so the site's list, WordPress's
 *   matching rules (each line a case-insensitive substring of any field) and the plugins hooked to its action apply
 *   unchanged. The fields are those WordPress checks for a logged-in commenter: the author's name, the e-mail address
 *   of their account, their URL (none: Quelora comments carry none), the text, the client's address and user agent.
 *
 * Native WordPress moves a matching comment to the trash; Quelora has no trash for refused text, so the pipeline
 * refuses it.
 */
final class DisallowedKeys
{
    /** @var Closure(int): string */
    private Closure $authorName;

    /** @var Closure(int): string */
    private Closure $email;

    /** @var Closure(int, ?int): bool */
    private Closure $exempt;

    /** @var Closure(string, string, string, string, string, string): bool */
    private Closure $listed;

    /**
     * @param Closure(int): string     $authorName The name of a WordPress user as their comments show it.
     * @param Closure(int): string     $email      The e-mail address of a WordPress user's account.
     * @param Closure(int, ?int): bool $exempt     Whether a user's comments on a WordPress post skip the list: a
     *                                             moderator, or the post's author.
     * @param Closure(string, string, string, string, string, string): bool $listed Whether a comment matches the
     *                                             list: author, e-mail, URL, text, IP address, user agent
     *                                             (wp_check_comment_disallowed_list() in WordPress).
     */
    public function __construct(Closure $authorName, Closure $email, Closure $exempt, Closure $listed)
    {
        $this->authorName = $authorName;
        $this->email = $email;
        $this->exempt = $exempt;
        $this->listed = $listed;
    }

    /**
     * Whether the site's Disallowed Comment Keys refuse the text.
     *
     * @param string        $text     The cleaned comment text.
     * @param int|null      $wpPostId The WordPress post the comment is on; null when the post has none.
     * @param CommentSender $sender   The writer and the request's origin.
     */
    public function refuses(string $text, ?int $wpPostId, CommentSender $sender): bool
    {
        if (($this->exempt)($sender->userId, $wpPostId)) {
            return false;
        }

        return ($this->listed)(
            ($this->authorName)($sender->userId),
            ($this->email)($sender->userId),
            '',
            $text,
            $sender->ip,
            $sender->userAgent
        );
    }
}
