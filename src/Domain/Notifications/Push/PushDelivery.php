<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Push;

use Closure;
use InvalidArgumentException;
use Quelora\Comments\Infrastructure\Crypto\CryptoUnavailable;
use Quelora\Comments\Infrastructure\Crypto\InvalidEncryptionKey;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Push\PushSubscriptionRepository;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Integrations\WebPush\PushKeys;
use Quelora\Comments\Integrations\WebPush\PushOutcome;
use Quelora\Comments\Integrations\WebPush\PushTransport;
use Quelora\Comments\Integrations\WebPush\VapidToken;

/**
 * Sends one push message to a batch of subscriptions and keeps the table clean (decision D141): a subscription the
 * push service reports gone (404, 410) is removed at once; 429, server errors and missing answers are handed back
 * for a later try; other refusals count as failures.
 *
 * After each batch the action `quelora_comments_push_batch_sent` receives the counts
 * `['sent' => int, 'failed' => int, 'removed' => int]`, for metrics (stage 10 plans to store them; nothing here
 * does). Without readable VAPID keys nothing is sent and every subscription of the batch counts as failed.
 */
final class PushDelivery
{
    /** The action fired after each batch. */
    public const ACTION = 'quelora_comments_push_batch_sent';

    /** @var Closure(array{sent: int, failed: int, removed: int}): void */
    private Closure $report;

    /**
     * @param PushKeys                   $keys          The site's VAPID keys.
     * @param PushTransport              $transport     Encrypts and posts each message.
     * @param PushSubscriptionRepository $subscriptions Removes the subscriptions that are gone.
     * @param Closure(): string          $subject       The VAPID contact (`https:` or `mailto:`).
     * @param (Closure(array{sent: int, failed: int, removed: int}): void)|null $report Receives each batch's counts;
     *                                                  do_action() of ACTION by default.
     */
    public function __construct(
        private PushKeys $keys,
        private PushTransport $transport,
        private PushSubscriptionRepository $subscriptions,
        private Closure $subject,
        ?Closure $report = null
    ) {
        $this->report = $report ?? static function (array $counts): void {
            do_action(self::ACTION, $counts);
        };
    }

    /**
     * Sends `$message` (JSON) to each subscription, until `$deadline` passes.
     *
     * @param list<PushSubscriptionRecord> $subscriptions
     * @throws DatabaseError
     * @throws InvalidEncryptionKey When the configured encryption key is malformed.
     * @throws CryptoUnavailable    When OpenSSL is missing.
     * @throws InvalidArgumentException When the message is too long.
     */
    public function deliver(array $subscriptions, string $message, ?Deadline $deadline = null): PushBatch
    {
        $batch = new PushBatch();
        if ([] === $subscriptions) {
            return $batch;
        }
        $keys = $this->keys->signingKeys();
        if (null === $keys) {
            $batch->failed = count($subscriptions);
            ($this->report)($batch->counts());

            return $batch;
        }
        $vapid = new VapidToken($keys[0], $keys[1], ($this->subject)());
        foreach ($subscriptions as $subscription) {
            if (null !== $deadline && $deadline->passed()) {
                $batch->deferred[] = $subscription->id;
                continue;
            }
            $outcome = $this->transport->send(
                $subscription->endpoint,
                $subscription->p256dh,
                $subscription->auth,
                $message,
                $vapid
            );
            $this->count($batch, $subscription, $outcome);
        }
        ($this->report)($batch->counts());

        return $batch;
    }

    /**
     * Records one outcome; removes a subscription that is gone.
     *
     * @throws DatabaseError
     */
    private function count(PushBatch $batch, PushSubscriptionRecord $subscription, PushOutcome $outcome): void
    {
        switch ($outcome->kind) {
            case PushOutcome::SENT:
                ++$batch->sent;
                break;
            case PushOutcome::GONE:
                $this->subscriptions->delete($subscription->id);
                ++$batch->removed;
                break;
            case PushOutcome::RETRY:
                ++$batch->failed;
                $batch->retry[] = $subscription->id;
                $batch->retryAfterMs = max($batch->retryAfterMs, (int) $outcome->retryAfterMs);
                break;
            default:
                ++$batch->failed;
        }
    }
}
