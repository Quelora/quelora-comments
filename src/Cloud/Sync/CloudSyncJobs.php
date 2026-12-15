<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Sync;

use Quelora\Comments\Cloud\Seo\CloudSeoRefreshJob;

/**
 * The cloud sync job types (specs/cloud-mode.md §6.4) and their limits.
 */
final class CloudSyncJobs
{
    /**
     * Every cloud job type: paused together (CloudSyncPause), shown together (CloudSyncStatus). The SEO refresh reads
     * the cloud rather than writing to it, but needs the same connection.
     */
    public const TYPES = [
        CloudPostUpsertJob::TYPE,
        CloudPostStatusJob::TYPE,
        CloudProfileUpsertJob::TYPE,
        CloudProfileEraseJob::TYPE,
        CloudBackfillJob::TYPE,
        CloudSeoRefreshJob::TYPE,
    ];

    /**
     * The cloud job types that send site data (posts, their trash state, user accounts): held while the cloud's current
     * terms are not accepted (CloudTerms, decision D149). The erasure of a deleted account and the SEO refresh are not
     * among them: the first only asks the cloud to forget what it holds, the second reads.
     */
    public const SENDING = [
        CloudPostUpsertJob::TYPE,
        CloudPostStatusJob::TYPE,
        CloudProfileUpsertJob::TYPE,
        CloudBackfillJob::TYPE,
    ];

    /** Posts or users per call (§6.4). */
    public const BATCH = 50;

    /**
     * Attempts of the sync jobs: with the queue's backoff (1, 2, 4 … 60 minutes) about six hours of failures, so an
     * outage of the cloud does not lose a change; a job that still fails shows as failed, and the backfill resends
     * everything.
     */
    public const MAX_ATTEMPTS = 12;

    /**
     * Attempts of the erasure of a deleted account, retried until it succeeds (§6.1): hourly for about six weeks
     * once the backoff reaches its maximum.
     */
    public const ERASE_MAX_ATTEMPTS = 1000;
}
