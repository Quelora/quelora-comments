<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Domain\Profiles\UserIdentity;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use Quelora\Comments\Infrastructure\Settings\ClientId;

/**
 * "Sync on first mint" (specs/cloud-mode.md §5.2, decision D97): cloud tokens carry no e-mail address, so the cloud
 * learns it from the profile sync. When a user gets a token in cloud mode and was never synced to this site's cloud
 * client, one `cloud-profile-upsert` job is queued; the token request itself never calls the cloud.
 *
 * The state lives in the user meta `_quelora_comments_cloud_synced`, one entry per `cid` (users are shared by the
 * sites of a network): `{"<cid>": {"queuedAt": <unix time>, "syncedAt": <unix time>}}`. A user with `syncedAt` is not
 * queued again; one queued less than an hour ago neither, so the renewals of one visit queue one job.
 */
final class CloudProfileSync
{
    /** The user meta of the sync state. */
    public const META = '_quelora_comments_cloud_synced';

    /** Seconds after which a queued sync that never succeeded is queued again. */
    public const REQUEUE_AFTER = 3600;

    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param CloudMode      $mode     The site's mode.
     * @param ClientId       $clientId The site's `cid`.
     * @param JobQueue       $queue    Receives the sync job.
     * @param Closure(): int $clock    Current Unix time in seconds.
     */
    public function __construct(
        private CloudMode $mode,
        private ClientId $clientId,
        private JobQueue $queue,
        Closure $clock
    ) {
        $this->clock = $clock;
    }

    /**
     * After a token was minted for the user: queues their first sync in cloud mode. A queue that cannot take the job
     * costs the user nothing: the next token tries again, and the cloud creates the profile on the first write anyway.
     */
    public function minted(UserIdentity $user): void
    {
        if (CloudMode::CLOUD !== $this->mode->current()) {
            return;
        }
        $cid = $this->clientId->current();
        $entry = self::state($user->userId)[$cid] ?? [];
        $now = ($this->clock)();
        $queued = isset($entry['queuedAt']) && $now - $entry['queuedAt'] < self::REQUEUE_AFTER;
        if (isset($entry['syncedAt']) || $queued) {
            return;
        }
        try {
            $this->queue->enqueue(CloudProfileUpsertJob::TYPE, ['users' => [$user->userId]]);
        } catch (DatabaseError | UnknownJobType) {
            return;
        }
        self::record($user->userId, $cid, ['queuedAt' => $now]);
    }

    /**
     * Records that the cloud client of `$cid` accepted the user's profile.
     */
    public function synced(int $userId, string $cid): void
    {
        self::record($userId, $cid, ['syncedAt' => ($this->clock)()]);
    }

    /**
     * The user's sync state, by `cid`.
     *
     * @return array<string, array{queuedAt?: int, syncedAt?: int}>
     */
    public static function state(int $userId): array
    {
        $value = get_user_meta($userId, self::META, true);
        if (!is_array($value)) {
            return [];
        }
        $state = [];
        foreach ($value as $cid => $entry) {
            if (!is_string($cid) || !is_array($entry)) {
                continue;
            }
            $state[$cid] = array_filter(
                array_intersect_key($entry, ['queuedAt' => true, 'syncedAt' => true]),
                'is_int'
            );
        }

        return $state;
    }

    /**
     * Merges values into the user's entry for `$cid`.
     *
     * @param array{queuedAt?: int, syncedAt?: int} $values
     */
    private static function record(int $userId, string $cid, array $values): void
    {
        $state = self::state($userId);
        $state[$cid] = $values + ($state[$cid] ?? []);
        update_user_meta($userId, self::META, $state);
    }
}
