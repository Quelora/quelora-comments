<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Admin\Status;

use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Domain\Posts\PostBackfillJob;
use Quelora\Comments\Domain\Posts\PublishedPostIds;
use Quelora\Comments\Infrastructure\Cache\ObjectCache;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\MigrationRunner;
use Quelora\Comments\Infrastructure\Http\ClientIp;
use Quelora\Comments\Infrastructure\Database\Repository\Posts\PostRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Integrations\NativeComments\NativeImport;

/**
 * Reads everything the status screen shows. Nothing here writes, except the client id, which is created when the
 * site has none yet (as on the site's first public request).
 */
final class StatusCollector
{
    /**
     * Bytes of the `DEPLOYED` file shown at most: a deployment marker is a line or two, not a log.
     */
    private const DEPLOYED_MAX_BYTES = 2048;

    /**
     * @param string           $version    The running plugin version.
     * @param string           $pluginDir  The plugin's root directory, with a trailing slash.
     * @param MigrationRunner  $migrations The stored and shipped schema versions.
     * @param ClientId         $clientId   The site's client id.
     * @param PostRepository   $posts      Quelora posts.
     * @param PublishedPostIds $published  Published WordPress posts.
     * @param EnabledPostTypes $types      The post types that take comments.
     * @param JobRepository    $jobs       The job queue.
     * @param ObjectCache      $cache      The object cache the plugin uses.
     * @param SecretAudit      $secrets    Whether stored secrets decrypt.
     * @param NativeImport|null $import    The import of native comments; null where it is not wired.
     * @param (\Closure(): CloudSummary)|null $cloud The mode and the cloud connection; null where it is not wired.
     * @param (\Closure(): (string|null))|null $aiModeration Whether WordPress's AI Client can answer the AI
     *                                                       moderation while this site moderates with it (one of
     *                                                       AiClient's states), null while it does not; null where
     *                                                       it is not wired.
     */
    public function __construct(
        private string $version,
        private string $pluginDir,
        private MigrationRunner $migrations,
        private ClientId $clientId,
        private PostRepository $posts,
        private PublishedPostIds $published,
        private EnabledPostTypes $types,
        private JobRepository $jobs,
        private ObjectCache $cache,
        private SecretAudit $secrets,
        private ?NativeImport $import = null,
        private ?\Closure $cloud = null,
        private ?\Closure $aiModeration = null
    ) {
    }

    /**
     * The current status.
     *
     * @throws DatabaseError When a count cannot be read (for example, before the tables exist).
     */
    public function collect(): StatusReport
    {
        $types = $this->types->all();
        $next = static function (string $hook): ?int {
            $time = wp_next_scheduled($hook);

            return false === $time ? null : (int) $time;
        };

        return new StatusReport(
            version: $this->version,
            deployed: $this->deployed(),
            schemaVersion: $this->migrations->storedVersion(),
            schemaTarget: $this->migrations->targetVersion(),
            clientId: $this->clientId->current(),
            queloraPosts: $this->posts->countActive(),
            publishedPosts: $this->published->count($types),
            postTypes: $types,
            backfillJobs: $this->jobs->countByStatus(PostBackfillJob::TYPE),
            persistentCache: $this->cache->isPersistent(),
            jobs: $this->jobs->countByStatus(),
            nextQueueRun: $next(JobScheduler::RUN_HOOK),
            nextPurgeRun: $next(JobScheduler::PURGE_HOOK),
            keyConstant: defined(WordPressKeySource::CONSTANT),
            secrets: $this->secrets->check(),
            import: $this->import?->status(),
            cloud: null === $this->cloud ? null : ($this->cloud)(),
            forwardingHeaders: ClientIp::requestForwardingHeaders(),
            clientIpFiltered: ClientIp::filtered(),
            aiModeration: null === $this->aiModeration ? null : ($this->aiModeration)()
        );
    }

    /**
     * The `DEPLOYED` file a deployment may leave in the plugin root (what was deployed and when), trimmed; null when
     * there is none.
     */
    private function deployed(): ?string
    {
        $file = $this->pluginDir . 'DEPLOYED';
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
        $contents = file_get_contents($file, false, null, 0, self::DEPLOYED_MAX_BYTES);

        return false === $contents ? null : trim($contents);
    }
}
