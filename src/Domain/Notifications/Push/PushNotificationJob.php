<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Push;

use Closure;
use Quelora\Comments\Domain\Follows\FollowingSwitch;
use Quelora\Comments\Domain\Notifications\Email\EmailMessages;
use Quelora\Comments\Domain\Notifications\Email\NotificationEmails;
use Quelora\Comments\Domain\Notifications\Email\WordPressMail;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Comments\CommentRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Follows\FollowRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Jobs\Backoff;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

/**
 * Sends one Web Push notification queued by PushNotifications (decision D141) to the recipient's subscriptions,
 * in one batch (PushDelivery).
 *
 * Everything is read again when the job runs, as for the e-mails (NotificationEmailJob): a member who turned push
 * off, lost their account, or whose comment was deleted or hidden meanwhile gets nothing, and nothing is sent while
 * push is off or the site is in cloud mode.
 *
 * The message is the JSON the widget's service worker reads (`sw.js`): `title` and `body` are the texts of the
 * e-mails and of the cloud's push (`comment.*`, `post_mentioned.*`, `follower.*`, `follow_request.*`,
 * `follow_approved.*`, services.md §16) in the recipient's language, as plain text; `url` opens the comment on the
 * post's page (`#QUELORA-Q-…`), or the home page for a follow; `type`, `entity`, `commentId`, `replyId` as the cloud
 * sends them; `icon` is the site icon when there is one.
 *
 * Subscriptions the push service could not take now (429, 5xx, no answer) are tried again by a new job of the same
 * notification holding only them (`only`), after the longer of the service's `Retry-After` and the queue's backoff,
 * up to MAX_RETRIES times; so a retry never sends the message twice to the subscriptions that got it. Those the
 * runner had no time for go to a new job at once.
 */
final class PushNotificationJob implements JobHandler
{
    public const TYPE = 'push-notification';

    /** Later tries of the subscriptions that could not take the message. */
    public const MAX_RETRIES = 3;

    /** Characters of a comment or title quoted in the body. */
    private const QUOTE_LENGTH = 100;

    /** Characters of the body at most. */
    private const BODY_LENGTH = 240;

    /** @var Closure(): bool */
    private Closure $enabled;

    /** @var Closure(): string */
    private Closure $icon;

    /**
     * @param ProfileRepository          $profiles      Recipient and actor.
     * @param CommentRepository          $comments      The comment and its parent.
     * @param PostRepository             $posts         The post, for its title and page.
     * @param FollowRepository           $follows       Whether a follow notification still holds.
     * @param FollowingSwitch            $following     Whether members can follow each other.
     * @param PushSubscriptionRepository $subscriptions The recipient's subscriptions.
     * @param PushDelivery               $delivery      Sends the batch.
     * @param EmailMessages              $messages      The localized texts.
     * @param WordPressMail              $site          Locales, permalinks and the home page.
     * @param JobQueue                   $queue         Queues the retries.
     * @param Closure(): bool            $enabled       Whether push is on and the site is in local mode.
     * @param Closure(): string          $icon          The site icon's URL, or `''`.
     */
    public function __construct(
        private ProfileRepository $profiles,
        private CommentRepository $comments,
        private PostRepository $posts,
        private FollowRepository $follows,
        private FollowingSwitch $following,
        private PushSubscriptionRepository $subscriptions,
        private PushDelivery $delivery,
        private EmailMessages $messages,
        private WordPressMail $site,
        private JobQueue $queue,
        Closure $enabled,
        Closure $icon
    ) {
        $this->enabled = $enabled;
        $this->icon = $icon;
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $kind = $payload['kind'] ?? null;
        $recipientId = $payload['recipient'] ?? null;
        $actorId = $payload['actor'] ?? null;
        $follow = in_array($kind, NotificationEmails::FOLLOW_KINDS, true);
        if (
            !is_string($kind) || !is_string($recipientId) || !is_string($actorId)
            || (!$follow && !in_array($kind, NotificationEmails::KINDS, true))
            || (!$follow && !is_string($payload['comment'] ?? null))
            || !($this->enabled)()
        ) {
            // Not a payload PushNotifications wrote, or push is off: nothing to send, and a retry would not change it.
            return;
        }
        $recipient = $this->profiles->findById($recipientId);
        $actor = $this->profiles->findById($actorId);
        if (
            null === $recipient || null === $actor || $actor->isDeleted
            || !PushNotifications::wanted($recipient, $kind)
        ) {
            return;
        }
        $message = $follow
            ? $this->followMessage($kind, $recipient, $actor)
            : $this->commentMessage($kind, $recipient, $actor, (string) $payload['comment']);
        if (null === $message) {
            return;
        }
        $only = $payload['only'] ?? null;
        $only = is_array($only) ? array_values(array_filter($only, 'is_string')) : null;
        $subscriptions = $this->subscriptions->forProfile($recipient->id, $only);
        $batch = $this->delivery->deliver($subscriptions, (string) wp_json_encode($message), $deadline);
        $this->again($payload, $batch);
    }

    /**
     * Queues the retries and the deferred subscriptions of a batch.
     *
     * @param array<mixed> $payload
     * @throws DatabaseError
     */
    private function again(array $payload, PushBatch $batch): void
    {
        $attempt = is_int($payload['attempt'] ?? null) ? $payload['attempt'] : 0;
        if ([] !== $batch->deferred) {
            $this->queue->enqueue(self::TYPE, ['only' => $batch->deferred] + $payload);
        }
        if ([] !== $batch->retry && $attempt < self::MAX_RETRIES) {
            $delay = min(RetryLater::MAX_MS, max(Backoff::delayMs($attempt + 1), $batch->retryAfterMs));
            $this->queue->enqueue(self::TYPE, ['only' => $batch->retry, 'attempt' => $attempt + 1] + $payload, $delay);
        }
    }

    /**
     * The message about a comment, reply or mention; null when it no longer holds.
     *
     * @return array<string, string|null>|null
     * @throws DatabaseError
     */
    private function commentMessage(
        string $kind,
        ProfileRecord $recipient,
        ProfileRecord $actor,
        string $commentId
    ): ?array {
        $comment = $this->comments->findById($commentId);
        if (null === $comment || !$comment->visible) {
            return null;
        }
        $post = $this->posts->findById($comment->post);
        $parent = null === $comment->parent ? null : $this->comments->findById($comment->parent);
        if (null === $post || (NotificationEmails::REPLY === $kind && (null === $parent || !$parent->visible))) {
            return null;
        }
        $vars = ['name' => $actor->name];
        if (NotificationEmails::REPLY === $kind) {
            $vars['comment'] = self::quote($parent->text);
        } elseif (NotificationEmails::COMMENT === $kind) {
            $vars['comment'] = self::quote((string) $post->title);
        }
        $key = NotificationEmails::MENTION === $kind ? 'post_mentioned' : 'comment';
        // A post without a WordPress post (an admin-created one) keeps the address it was created with.
        $page = $this->site->permalink($post->wpPostId) ?? $post->link;

        $url = null === $page || '' === $page ? null : self::link($page, $comment);

        return $this->message($recipient, $key, $vars, $kind, $url) + [
            'entity' => $comment->entity,
            'commentId' => $comment->parent ?? $comment->id,
            'replyId' => null === $comment->parent ? null : $comment->id,
        ];
    }

    /**
     * The message about a follow, a request or its approval; null when it no longer holds.
     *
     * @return array<string, string|null>|null
     * @throws DatabaseError
     */
    private function followMessage(string $kind, ProfileRecord $recipient, ProfileRecord $actor): ?array
    {
        if (!$this->following->enabled()) {
            return null;
        }
        $holds = match ($kind) {
            NotificationEmails::FOLLOWER => null !== $this->follows->find($actor->id, $recipient->id),
            NotificationEmails::FOLLOW_REQUEST => null !== $this->follows->pendingRequest($actor->id, $recipient->id),
            default => null !== $this->follows->find($recipient->id, $actor->id),
        };

        return $holds
            ? $this->message($recipient, $kind, ['name' => $actor->name], $kind, $this->site->homeUrl())
            : null;
    }

    /**
     * Title, body, type, link and icon in the recipient's language.
     *
     * @param array<string, string> $vars
     * @return array<string, string|null>
     */
    private function message(ProfileRecord $recipient, string $key, array $vars, string $kind, ?string $url): array
    {
        $language = $this->language($recipient);
        $body = $this->messages->text($key . '.message', $language, $vars);
        $message = [
            'title' => $this->messages->text($key . '.title', $language, $vars),
            'body' => self::shorten($body, self::BODY_LENGTH),
            'type' => $kind,
            'url' => $url ?? $this->site->homeUrl(),
        ];
        $icon = ($this->icon)();
        if ('' !== $icon) {
            $message['icon'] = $icon;
        }

        return $message;
    }

    /**
     * The first language with texts among the profile's `locale` and interface language, the account's locale and
     * the site's (as for the e-mails); English otherwise.
     */
    private function language(ProfileRecord $recipient): string
    {
        $candidates = [
            (string) $recipient->locale,
            $recipient->settings->interfaceDefaultLanguage,
            $this->site->userLocale((int) $recipient->wpUserId),
            $this->site->siteLocale(),
        ];
        foreach ($candidates as $candidate) {
            if ('' !== $candidate && $this->messages->knows($candidate)) {
                return EmailMessages::language($candidate);
            }
        }

        return EmailMessages::FALLBACK;
    }

    /**
     * The comment on the post's page: `#QUELORA-Q-{entity}-{comment}`, or `-{parent}-{reply}` for a reply.
     */
    private static function link(string $page, CommentRecord $comment): string
    {
        $ids = null === $comment->parent ? [$comment->id] : [$comment->parent, $comment->id];

        return $page . '#QUELORA-Q-' . implode('-', [$comment->entity, ...$ids]);
    }

    /**
     * A quoted text, cut with `...` like the activity previews.
     */
    private static function quote(string $text): string
    {
        return self::shorten($text, self::QUOTE_LENGTH);
    }

    /**
     * At most `$length` characters, then `...`.
     */
    private static function shorten(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length) . '...' : $text;
    }
}
