<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Api\Admin\Jobs;

use Quelora\Comments\Cloud\Export\ExportJob;
use Quelora\Comments\Cloud\Import\ImportJob;
use Quelora\Comments\Cloud\Sync\CloudBackfillJob;
use Quelora\Comments\Cloud\Sync\CloudSyncJobs;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;

/**
 * The jobs the jobs screen lists (specs/admin-api.md §3.6, Q9; decision D50): the plugin's own job types, not the
 * original's (`reputation`, `suggestion`, `activity`, `gravity-decay` are not ported).
 *
 * - `activity-purge`: the daily purge of old activities; switching it off removes its daily event.
 * - `posts-backfill`: creates the rows of published posts that lack one; the plugin queues it on activation, upgrade
 *   and when a post type is enabled, so it cannot be switched off (read-only), only run by hand.
 * - `comments-import`: the import of native WordPress comments (stage 4.8; D50: import batches join the list), queued
 *   on demand and continued by its own batches; read-only, run by hand here, from the status screen or WP-CLI.
 * - `cloud-export`: the steps of an export to Quelora Cloud (stage 5.6; D50: export batches join the list), queued by
 *   the Cloud tab; read-only, and "run now" only makes a step that waits for its retry due at once (an export starts
 *   from the Cloud tab, never from here).
 * - `cloud-import`: the steps of an import from Quelora Cloud (stage 5.8; D50), queued by the confirmation of a
 *   checked package; read-only, and "run now" only makes a step that waits for its retry due at once.
 *
 * In cloud mode the cloud sync jobs join the list (specs/cloud-mode.md §6.4, decision D103: the jobs screen shows
 * the sync queue), read-only: `cloud-backfill`, which "run now" queues from the start, and the jobs queued by
 * WordPress events and page views (`cloud-post-upsert`, `cloud-post-status`, `cloud-profile-upsert`,
 * `cloud-profile-erase`, `cloud-seo-refresh`), for which "run now" retries the ones that wait at once.
 *
 * The queue runner itself (every minute) is not listed: switching it off would stop every job, and running it by
 * hand is what "run now" does. No job takes parameters, so none has a `configSchema`.
 *
 * The job types of the enabled extensions follow the plugin's (specs/gamification.md §11.1 item 4): a recurring one
 * with its WP-Cron event and recurrence, which can be switched off like the purge; one queued on demand read-only.
 */
final class JobCatalog
{
    /**
     * @param ExtensionPoints|null $extensions The enabled extensions' job types; null for none.
     */
    public function __construct(private ?ExtensionPoints $extensions = null)
    {
    }

    /**
     * The jobs, by key.
     *
     * @param bool $cloud Whether the site is in cloud mode.
     * @return array<string, CatalogJob>
     */
    public function jobs(bool $cloud = false): array
    {
        $jobs = [
            ActivityPurgeJob::TYPE => new CatalogJob(ActivityPurgeJob::TYPE, JobScheduler::PURGE_HOOK, 'daily', false),
            PostBackfillJob::TYPE => new CatalogJob(PostBackfillJob::TYPE, JobScheduler::RUN_HOOK, '', true),
            NativeImportJob::TYPE => new CatalogJob(NativeImportJob::TYPE, JobScheduler::RUN_HOOK, '', true),
            ExportJob::TYPE => new CatalogJob(ExportJob::TYPE, JobScheduler::RUN_HOOK, '', true),
            ImportJob::TYPE => new CatalogJob(ImportJob::TYPE, JobScheduler::RUN_HOOK, '', true),
        ];
        if ($cloud) {
            foreach (CloudSyncJobs::TYPES as $type) {
                $jobs[$type] = new CatalogJob($type, JobScheduler::RUN_HOOK, '', true);
            }
        }
        foreach (null === $this->extensions ? [] : $this->extensions->jobs() as $job) {
            $jobs[$job->type] ??= null === $job->recurrence
                ? new CatalogJob($job->type, JobScheduler::RUN_HOOK, '', true)
                : new CatalogJob($job->type, $job->hook(), $job->recurrence, false);
        }

        return $jobs;
    }

    /**
     * A job by key, or null.
     *
     * @param bool $cloud Whether the site is in cloud mode.
     */
    public function find(string $key, bool $cloud = false): ?CatalogJob
    {
        return $this->jobs($cloud)[$key] ?? null;
    }

    /**
     * Whether "run now" retries the job's waiting runs instead of queuing a new one: the cloud jobs queued by
     * WordPress events, which carry the posts or users they send, and the export's and import's steps, which carry
     * their run.
     */
    public static function retriesOnTrigger(string $key): bool
    {
        return ExportJob::TYPE === $key
            || ImportJob::TYPE === $key
            || (in_array($key, CloudSyncJobs::TYPES, true) && CloudBackfillJob::TYPE !== $key);
    }

    /**
     * The hook shown as a run's queue: its job's, or the queue runner's for a type the screen does not list.
     */
    public function queueOf(string $type): string
    {
        return $this->jobs()[$type]->queueName ?? JobScheduler::RUN_HOOK;
    }
}
