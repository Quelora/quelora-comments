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
 * `cloud-profile-upsert` (specs/cloud-mode.md §6.4, §7.1): sends up to 50 WordPress users to the cloud's profiles
 * batch-upsert with the site key (scope `sync`), and records each as synced to this `cid` (CloudProfiles).
 * Payload: `{"users": [<user id>, ...]}`.
 *
 * Queued by the first token of a user never synced (stage 5.3, §5.2) and by `user_register` and `profile_update` in
 * cloud mode, coalesced per request (CloudSyncHooks). Outside cloud mode the job does nothing (CloudSyncGate).
 */
final class CloudProfileUpsertJob implements JobHandler
{
    /** The job type. */
    public const TYPE = 'cloud-profile-upsert';

    /**
     * @param CloudSyncGate $gate     Cloud mode, pause and retries.
     * @param CloudProfiles $profiles Sends the users.
     */
    public function __construct(private CloudSyncGate $gate, private CloudProfiles $profiles)
    {
    }

    /**
     * The payload for some users.
     *
     * @param list<int> $userIds
     * @return array{users: list<int>}
     */
    public static function payload(array $userIds): array
    {
        return ['users' => $userIds];
    }

    /**
     * {@inheritDoc}
     *
     * @throws CloudFailure When the cloud did not accept the batch; the queue retries.
     * @throws RetryLater   When the cloud asked to wait.
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $ids = is_array($payload['users'] ?? null) ? array_values($payload['users']) : [];
        $this->gate->run(fn (CloudSyncApi $api) => $this->profiles->send($api, $ids));
    }
}
