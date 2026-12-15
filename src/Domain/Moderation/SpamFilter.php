<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Moderation;

use Quelora\Comments\Domain\Comments\CommentSender;

/**
 * Asks a spam service whether a new comment or reply is spam. The comment pipeline asks for every new comment and
 * reply, never for an edit; whether a service is available is the implementation's business (Akismet\AkismetSpamFilter
 * asks Akismet when the site runs it with a key).
 */
interface SpamFilter
{
    /**
     * Whether the service judges the text spam. Without a verdict (no service, network error, unexpected answer) the
     * text is not spam: the check fails open.
     *
     * @param string        $text      The cleaned comment text.
     * @param bool          $isReply   A reply rather than a top-level comment.
     * @param string|null   $permalink The post's address; null when unknown.
     * @param CommentSender $sender    The writer and the request's origin.
     */
    public function isSpam(string $text, bool $isReply, ?string $permalink, CommentSender $sender): bool;
}
