<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Notifications\Push;

/**
 * What one batch of push messages did: the counts the `quelora_comments_push_batch_sent` action receives, and the
 * subscriptions to try again.
 */
final class PushBatch
{
    /** Accepted by the push services. */
    public int $sent = 0;

    /** Not delivered in this batch (refused, or to be tried again: those count again in the batch that retries). */
    public int $failed = 0;

    /** Removed: the push service reported them gone (404, 410), or their endpoint is not one the site calls. */
    public int $removed = 0;

    /**
     * Subscription ids to try again after a wait (429, 5xx, no answer).
     *
     * @var list<string>
     */
    public array $retry = [];

    /** The longest wait the services asked for (`Retry-After`), in milliseconds. */
    public int $retryAfterMs = 0;

    /**
     * Subscription ids not tried because the runner's time was up: sent by the next run, without counting a failure.
     *
     * @var list<string>
     */
    public array $deferred = [];

    /**
     * The counts, as the action receives them.
     *
     * @return array{sent: int, failed: int, removed: int}
     */
    public function counts(): array
    {
        return ['sent' => $this->sent, 'failed' => $this->failed, 'removed' => $this->removed];
    }
}
