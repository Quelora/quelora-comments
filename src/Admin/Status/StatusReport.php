<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Integrations\NativeComments\ImportStatus;

/**
 * What the status screen shows, read once per page view. Plain values only, so the view needs no service.
 *
 * @immutable
 */
final class StatusReport
{
    /**
     * @param string             $version           The running plugin version.
     * @param string|null        $deployed          Contents of the `DEPLOYED` file of the plugin root, if any.
     * @param int|null           $schemaVersion     The schema version stored in the database; null before the first
     *                                              migration.
     * @param int                $schemaTarget      The newest schema version the plugin ships.
     * @param string             $clientId          The site's client id.
     * @param int                $queloraPosts      Active Quelora posts.
     * @param int                $publishedPosts    Published WordPress posts of the enabled types.
     * @param list<string>       $postTypes         The enabled post types.
     * @param array<string, int> $backfillJobs      Posts backfill jobs by status.
     * @param bool               $persistentCache   Whether the site has a persistent object cache (decision D70).
     * @param array<string, int> $jobs              Every job by status.
     * @param int|null           $nextQueueRun      Unix time of the next queue runner event; null when unscheduled.
     * @param int|null           $nextPurgeRun      Unix time of the next activity purge event; null when unscheduled.
     * @param bool               $keyConstant       Whether `QUELORA_COMMENTS_ENCRYPTION_KEY` is defined.
     * @param SecretHealth       $secrets           Whether the stored secrets still decrypt.
     * @param ImportStatus|null  $import            The import of native comments; null where it is not wired.
     * @param CloudSummary|null  $cloud             The mode and the cloud connection; null where it is not wired.
     * @param list<string>       $forwardingHeaders The forwarding headers (X-Forwarded-For, …) of the request that
     *                                              shows the screen (finding S-10).
     * @param bool               $clientIpFiltered  Whether the `quelora_comments_client_ip` filter is used.
     * @param string|null        $aiModeration      Whether WordPress's AI Client can answer the AI moderation (one
     *                                              of AiClient's states) while this site moderates with it; null
     *                                              while it does not.
     */
    public function __construct(
        public string $version,
        public ?string $deployed,
        public ?int $schemaVersion,
        public int $schemaTarget,
        public string $clientId,
        public int $queloraPosts,
        public int $publishedPosts,
        public array $postTypes,
        public array $backfillJobs,
        public bool $persistentCache,
        public array $jobs,
        public ?int $nextQueueRun,
        public ?int $nextPurgeRun,
        public bool $keyConstant,
        public SecretHealth $secrets,
        public ?ImportStatus $import = null,
        public ?CloudSummary $cloud = null,
        public array $forwardingHeaders = [],
        public bool $clientIpFiltered = false,
        public ?string $aiModeration = null
    ) {
    }
}
