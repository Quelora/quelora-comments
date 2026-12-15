<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Http\CloudFailure;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;

/**
 * `cloud-post-upsert` (specs/cloud-mode.md §6.4, §7.1): sends up to 50 published posts of the enabled types to the
 * cloud's nodes batch-upsert with the site key (scope `sync`). Payload: `{"posts": [<post id>, ...]}`.
 *
 * Queued by `wp_after_insert_post` in cloud mode, coalesced per request (CloudSyncHooks). The posts are read when the
 * job runs, so a post saved several times is sent as it is then; one that is no longer public is left out, and one
 * that WordPress had sent to the cloud's trash is restored after the upsert (CloudPostItems::send(), decision D111).
 * Outside cloud mode the job does nothing (CloudSyncGate).
 */
final class CloudPostUpsertJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-post-upsert';

    /**
     * @param CloudSyncGate  $gate  Cloud mode, pause and retries.
     * @param CloudPostItems $items The posts' items.
     */
    public function __construct(private CloudSyncGate $gate, private CloudPostItems $items)
    {
    }

    /**
     * The payload for some posts.
     *
     * @param list<int> $postIds
     * @return array{posts: list<int>}
     */
    public static function payload(array $postIds): array
    {
        return ['posts' => $postIds];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure When the cloud did not accept the batch; the queue retries.
     * @throws RetryLater   When the cloud asked to wait.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        if (!$this->gate->open()) {
            return;
        }
        $ids = is_array($payload['posts'] ?? null) ? array_values(array_filter($payload['posts'], 'is_int')) : [];
        $posts = $this->items->load($ids);
        if ([] === $posts) {
            return;
        }
        $this->gate->run(fn (CloudSyncApi $api) => $this->items->send($api, $posts));
    }
}
