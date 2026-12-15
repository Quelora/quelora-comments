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
 * `cloud-post-status` (specs/cloud-mode.md §6.4, C7): moves a post to the cloud's trash or restores it, P4 or P5 with
 * the site key (scope `admin`). Payload: `{"entity": "<24 hex>", "trash": true|false}`.
 *
 * Queued once per `trashed_post` or `untrashed_post` in cloud mode (CloudSyncHooks). A cloud that has no post in the
 * state the call changes (a 404: already done, or a post never synced) counts as done. Outside cloud mode the job
 * does nothing (CloudSyncGate).
 */
final class CloudPostStatusJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-post-status';

    /**
     * @param CloudSyncGate $gate Cloud mode, pause and retries.
     */
    public function __construct(private CloudSyncGate $gate)
    {
    }

    /**
     * The payload of a trash (true) or a restore (false).
     *
     * @return array{entity: string, trash: bool}
     */
    public static function payload(string $entity, bool $trash): array
    {
        return ['entity' => $entity, 'trash' => $trash];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure When the cloud did not accept the call; the queue retries.
     * @throws RetryLater   When the cloud asked to wait.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $entity = $payload['entity'] ?? null;
        if (!is_string($entity) || 1 !== preg_match('/^[0-9a-f]{24}$/D', $entity)) {
            return;
        }
        $trash = true === ($payload['trash'] ?? null);
        $this->gate->run(static function (CloudSyncApi $api) use ($entity, $trash): void {
            $api->setPostTrashed($entity, $trash);
        });
    }
}
