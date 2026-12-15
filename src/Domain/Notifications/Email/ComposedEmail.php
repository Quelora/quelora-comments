<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

/**
 * A notification e-mail ready for `wp_mail()`: its subject, its HTML and its extra headers (NotificationEmailComposer).
 *
 * @immutable
 */
final class ComposedEmail
{
    /**
     * @param string       $subject The subject, plain text on one line.
     * @param string       $html    The HTML document.
     * @param list<string> $headers Extra headers, `Name: value`, without the content type (WordPressMail::send()).
     */
    public function __construct(
        public string $subject,
        public string $html,
        public array $headers
    ) {
    }
}
