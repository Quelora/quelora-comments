<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Seo;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Infrastructure\Settings\ClientId;

/**
 * What the no-JavaScript list (RecentComments) shows in cloud mode (specs/cloud-mode.md §6.2, decisions D105, D110):
 * the post's snapshot of the cloud's public thread, never a call to the cloud. A page view reads the snapshot (no query
 * with a persistent object cache, one otherwise) and, when it is missing or older than an hour, queues its refresh
 * (`cloud-seo-refresh`); meanwhile it shows the older snapshot, up to a day old, or nothing. So the page never waits on
 * the cloud: the budget of D105 is zero.
 *
 * While the site's cloud tenant is suspended (decision D150) the cloud serves nothing new and takes no comment, so the
 * last snapshot is still the thread as it stands: it is shown past MAX_AGE too, for as long as the transient lives
 * (each refresh queued renews it), so readers keep the existing comments. The status is read only for such an old
 * snapshot.
 *
 * Outside cloud mode it shows nothing and queues nothing; RecentComments asks it only in cloud mode.
 */
final class CloudRecentComments
{
    /** @var Closure(): int */
    private Closure $clock;

    /** @var Closure(): bool */
    private Closure $suspended;

    /**
     * @param CloudMode              $mode      The site's mode.
     * @param ClientId               $clientId  The site's `cid`.
     * @param CloudThreadSnapshots   $snapshots The snapshots.
     * @param JobQueue               $queue     Receives the refreshes.
     * @param Closure(): int         $clock     Current Unix time in seconds.
     * @param (Closure(): bool)|null $suspended Whether the tenant is suspended (CloudStatus); never when null.
     */
    public function __construct(
        private CloudMode $mode,
        private ClientId $clientId,
        private CloudThreadSnapshots $snapshots,
        private JobQueue $queue,
        Closure $clock,
        ?Closure $suspended = null
    ) {
        $this->clock = $clock;
        $this->suspended = $suspended ?? static fn (): bool => false;
    }

    /**
     * Whether the site is in cloud mode, where the list comes from the snapshots.
     */
    public function active(): bool
    {
        return CloudMode::CLOUD === $this->mode->current();
    }

    /**
     * What the list of the post shows: the comment total and the newest visible comments, or null for nothing. Queues
     * the snapshot's refresh when it is missing or old; a queue that cannot take the job costs the page nothing.
     *
     * @return array{total: int, comments: list<array{name: string, text: string, timestamp: string}>}|null
     */
    public function snapshot(int $postId): ?array
    {
        if ($postId <= 0 || !$this->active()) {
            return null;
        }
        $cid = $this->clientId->current();
        $now = ($this->clock)();
        $snapshot = $this->snapshots->find($postId, $cid);
        $fetchedAt = $snapshot['fetchedAt'] ?? null;
        $age = null === $fetchedAt ? null : $now - $fetchedAt;
        $queuedAt = $snapshot['queuedAt'] ?? null;
        if (
            (null === $age || $age >= CloudThreadSnapshots::FRESH)
            && (null === $queuedAt || $now - $queuedAt >= CloudThreadSnapshots::REQUEUE)
        ) {
            try {
                $this->queue->enqueue(CloudSeoRefreshJob::TYPE, CloudSeoRefreshJob::payload($postId));
                $this->snapshots->queued($postId, $cid, $now);
            } catch (DatabaseError | UnknownJobType) {
                // The next page view tries again.
            }
        }
        if (null === $snapshot || null === $age) {
            return null;
        }
        if ($age >= CloudThreadSnapshots::MAX_AGE && !($this->suspended)()) {
            return null;
        }

        return ['total' => $snapshot['total'], 'comments' => $snapshot['comments']];
    }
}
