<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Email;

use Quelora\Comments\Domain\Follows\FollowingSwitch;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use RuntimeException;

/**
 * Sends one notification e-mail queued by NotificationEmails (specs/services.md §15.1, §15.4, §15.5): composed in
 * the recipient's language by NotificationEmailComposer (template, branding and developer filters, §15.8), sent with
 * `wp_mail()`.
 *
 * Everything is read again when the job runs: a member who turned the e-mails off, lost their account or address,
 * or whose comment was deleted or hidden meanwhile gets nothing. A mailer that refuses the e-mail fails the job,
 * which the queue retries after 1 and 2 minutes (Backoff): 3 attempts, as the original's e-mail queue.
 *
 * The subject, body and button of each kind are NotificationEmailComposer's.
 *
 * `name` is the actor's handle (`actor.name`). The button opens the comment on the post's page with the widget's
 * deep link (`buildHashUrl`, services.md §14.2, on the post's permalink as Defect D1 asks). The follow e-mails
 * (decision D89) have no button: the original's `email.action_view_profile` opened the profile with the widget's
 * `#QUELORA-U-` link, and the site has no page that is sure to load the widget. They are sent only while following
 * is switched on and the follow, request or approval still holds.
 */
final class NotificationEmailJob implements JobHandler
{
    public const TYPE = 'notification-email';

    /**
     * Attempts, as the original's e-mail queue (services.md §15.1).
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * @param ProfileRepository  $profiles    Recipient and actor.
     * @param CommentRepository  $comments    The comment and its parent.
     * @param PostRepository     $posts       The post, for its title and page.
     * @param EmailMessages      $messages    The languages that have texts.
     * @param NotificationEmailComposer $composer The e-mail: texts, template, branding and filters.
     * @param UnsubscribeLinks   $unsubscribe The recipient's unsubscribe link.
     * @param WordPressMail      $mail        The recipient's address and locale, and the mailer.
     * @param FollowRepository   $follows     Whether a follow e-mail still holds.
     * @param FollowingSwitch    $following   Whether members can follow each other.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private CommentRepository $comments,
        private PostRepository $posts,
        private EmailMessages $messages,
        private NotificationEmailComposer $composer,
        private UnsubscribeLinks $unsubscribe,
        private WordPressMail $mail,
        private FollowRepository $follows,
        private FollowingSwitch $following
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     * @throws RuntimeException When `wp_mail()` refuses the e-mail.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $kind = $payload['kind'] ?? null;
        $recipientId = $payload['recipient'] ?? null;
        $actorId = $payload['actor'] ?? null;
        $commentId = $payload['comment'] ?? null;
        $follow = in_array($kind, NotificationEmails::FOLLOW_KINDS, true);
        if (
            !is_string($kind) || !is_string($recipientId) || !is_string($actorId)
            || (!$follow && (!in_array($kind, NotificationEmails::KINDS, true) || !is_string($commentId)))
        ) {
            // Not a payload NotificationEmails wrote: nothing to send, and a retry would not change that.
            return;
        }
        $recipient = $this->profiles->findById($recipientId);
        if (null === $recipient || !NotificationEmails::wanted($recipient, $kind)) {
            return;
        }
        $address = $this->mail->address((int) $recipient->wpUserId);
        $actor = $this->profiles->findById($actorId);
        if (null === $address || null === $actor || $actor->isDeleted) {
            return;
        }
        if ($follow) {
            if ($this->followHolds($kind, $recipient, $actor)) {
                $this->deliver($kind, $recipient, $address, $actor);
            }
            return;
        }
        $comment = $this->comments->findById((string) $commentId);
        if (null === $comment || !$comment->visible) {
            return;
        }
        $post = $this->posts->findById($comment->post);
        $parent = null === $comment->parent ? null : $this->comments->findById($comment->parent);
        if (null === $post || (NotificationEmails::REPLY === $kind && (null === $parent || !$parent->visible))) {
            return;
        }

        $quoted = match ($kind) {
            NotificationEmails::REPLY => $parent->text,
            NotificationEmails::COMMENT => (string) $post->title,
            default => '',
        };
        $this->deliver($kind, $recipient, $address, $actor, $quoted, $this->link($post, $comment));
    }

    /**
     * Whether the follow e-mail is still true: following is on and the actor still follows the recipient, still
     * waits for the recipient's answer, or is still followed by the recipient after the approval.
     *
     * @throws DatabaseError
     */
    private function followHolds(string $kind, ProfileRecord $recipient, ProfileRecord $actor): bool
    {
        if (!$this->following->enabled()) {
            return false;
        }

        return match ($kind) {
            NotificationEmails::FOLLOWER => null !== $this->follows->find($actor->id, $recipient->id),
            NotificationEmails::FOLLOW_REQUEST => null !== $this->follows->pendingRequest($actor->id, $recipient->id),
            default => null !== $this->follows->find($recipient->id, $actor->id),
        };
    }

    /**
     * Composes the e-mail in the recipient's language and hands it to the mailer; without `$actionUrl` it has no
     * button.
     *
     * @param string $quoted The parent's text for a reply, the post's title for a comment, else empty.
     * @throws RuntimeException When `wp_mail()` refuses the e-mail.
     */
    private function deliver(
        string $kind,
        ProfileRecord $recipient,
        string $address,
        ProfileRecord $actor,
        string $quoted = '',
        ?string $actionUrl = null
    ): void {
        [$language, $locale] = $this->languages($recipient);
        $email = $this->composer->compose(
            kind: $kind,
            actorName: $actor->name,
            quoted: $quoted,
            actionUrl: $actionUrl,
            language: $language,
            locale: $locale,
            userId: (int) $recipient->wpUserId,
            unsubscribeUrl: $this->unsubscribe->url($recipient->id)
        );
        if (!$this->mail->send($address, $email->subject, $email->html, $email->headers)) {
            // No address, name or text in the message: the jobs screen shows it.
            throw new RuntimeException('wp_mail() did not accept the notification e-mail.');
        }
    }

    /**
     * The comment on the post's page: `#QUELORA-Q-{entity}-{comment}`, or `-{parent}-{reply}` for a reply. Null when
     * the post has no address, and the e-mail then has no button.
     */
    private function link(PostRecord $post, CommentRecord $comment): ?string
    {
        // A post without a WordPress post (an admin-created one) keeps the address it was created with.
        $page = $this->mail->permalink($post->wpPostId) ?? $post->link;
        if (null === $page || '' === $page) {
            return null;
        }
        $ids = null === $comment->parent ? [$comment->id] : [$comment->parent, $comment->id];

        return $page . '#QUELORA-Q-' . implode('-', [$comment->entity, ...$ids]);
    }

    /**
     * The recipient's language and the WordPress locale of the template's fixed strings.
     *
     * The language is the first one with texts among: the profile's `locale` and interface language (what the widget
     * shows the member; `auto` names none), the account's locale, the site's; English otherwise. The template's
     * strings follow the account's or the site's locale when it has that language, else English.
     *
     * @return array{string, string}
     */
    private function languages(ProfileRecord $recipient): array
    {
        $userLocale = $this->mail->userLocale((int) $recipient->wpUserId);
        $siteLocale = $this->mail->siteLocale();
        $language = EmailMessages::FALLBACK;
        $candidates = [
            (string) $recipient->locale,
            $recipient->settings->interfaceDefaultLanguage,
            $userLocale,
            $siteLocale,
        ];
        foreach ($candidates as $candidate) {
            if ('' !== $candidate && $this->messages->knows($candidate)) {
                $language = EmailMessages::language($candidate);
                break;
            }
        }
        return [$language, NotificationEmailComposer::locale($language, $userLocale, $siteLocale)];
    }
}
