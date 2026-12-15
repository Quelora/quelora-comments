<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Domain\Posts;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;

/**
 * `posts-reconcile` (decision D157, specs/cloud-mode.md §6.5): queued by the switch back from cloud mode, it moves to
 * the trash, and unlinks, the Quelora posts whose WordPress posts went to WordPress's trash or were deleted while the
 * site was in cloud mode (PostReconciler). Paused while the site is in cloud mode (the local tables are frozen, D96).
 *
 * Payload: `{"after": <WordPress post id>}`. The linked posts are walked in WordPress post id order, in batches; when
 * the runner's budget is spent the job queues its continuation with the last id it reached, as the posts backfill
 * does (PostBackfillJob). A failed batch fails the job, which the queue retries from its payload: running a batch
 * again changes nothing.
 */
final class PostReconcileJob implements JobHandler
{
    public const TYPE = 'posts-reconcile';

    /** Linked posts per batch: one query of Quelora posts and one of WordPress statuses. */
    public const BATCH = 100;

    /**
     * @param PostReconciler $reconciler The rules.
     * @param JobQueue       $queue      Receives the continuation.
     * @param int            $batch      Posts per batch.
     */
    public function __construct(
        private PostReconciler $reconciler,
        private JobQueue $queue,
        private int $batch = self::BATCH
    ) {
    }

    /**
     * The payload of a reconcile that starts at the beginning, or continues after a WordPress post id.
     *
     * @return array{after: int}
     */
    public static function payload(int $afterId = 0): array
    {
        return ['after' => max(0, $afterId)];
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $after = is_int($payload['after'] ?? null) ? max(0, $payload['after']) : 0;
        do {
            $result = $this->reconciler->batch($after, $this->batch);
            $after = $result['last'];
        } while ($result['more'] && !$deadline->passed());

        if ($result['more']) {
            $this->queue->enqueue(self::TYPE, self::payload($after));
        }
    }
}
