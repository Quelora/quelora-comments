<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use Quelora\Comments\Cloud\CloudServices;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Migration\CloudExportPort;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\CommunityFingerprint;
use Quelora\Comments\Cloud\Migration\MigrationUpload;
use Quelora\Comments\Domain\Posts\EnabledPostTypes;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Infrastructure\Cache\CacheService;
use Quelora\Comments\Infrastructure\Cache\WordPressObjectCache;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- an uncached existence probe of the plugin's own tables.

/**
 * Builds the import from Quelora Cloud (CloudImport) the first time a route, a job or WP-CLI needs it, so a page view
 * builds and reads nothing for it.
 */
final class ImportServices
{
    /**
     * Whether an import writes the site's data now: what the migration's switches wait for (one option read, made
     * only when a switch is checked).
     *
     * @return Closure(): bool
     */
    public static function importing(OptionStore $options): Closure
    {
        return static fn (): bool => (new ImportRunStore($options))->summary()['working'];
    }

    /**
     * The migration (the import records itself in it and switches through it).
     *
     * @param Closure(): CloudExport $export
     * @param MigrationUpload|null   $upload The upload's jobs, where the upload is offered (routes, WP-CLI).
     */
    public static function migration(
        CloudServices $cloud,
        Closure $export,
        wpdb $db,
        TableRegistry $tables,
        OptionStore $options,
        ?MigrationUpload $upload = null
    ): CloudMigration {
        return $cloud->migration(
            new CloudExportPort($export),
            new CommunityFingerprint($db, $tables, $options),
            self::importing($options),
            $upload
        );
    }

    /**
     * Whether the site has a comment or a profile.
     */
    public static function hasCommunityData(wpdb $db, TableRegistry $tables): bool
    {
        foreach ([TableRegistry::COMMENTS, TableRegistry::PROFILES] as $table) {
            $found = $db->get_var($db->prepare('SELECT 1 FROM %i LIMIT 1', $tables->name($table)));
            if (null !== $found) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether visitors may register on the site (on a network, the network's setting).
     */
    public static function registrationOpen(): bool
    {
        if (is_multisite()) {
            return in_array(get_site_option('registration'), ['user', 'all'], true);
        }

        return (bool) get_option('users_can_register');
    }

    /**
     * The download of the package Quelora Cloud makes for the site (CloudFetch), built once on first use.
     *
     * @param Closure(): CloudImport $import The import the downloaded package goes to.
     * @return Closure(): CloudFetch
     */
    public static function fetch(
        CloudServices $cloud,
        OptionStore $options,
        Closure $import,
        JobQueue $queue,
        JobScheduler $scheduler,
        JobRepository $jobs,
        Clock $clock
    ): Closure {
        $fetch = null;

        return static function () use (
            &$fetch,
            $cloud,
            $options,
            $import,
            $queue,
            $scheduler,
            $jobs,
            $clock
        ): CloudFetch {
            return $fetch ??= new CloudFetch(
                new ImportRunStore($options),
                ExportStorage::forImports(),
                $cloud->mode(),
                static fn () => $cloud->client(),
                static fn (int $userId): ImportRun => $import()->beginFetch($userId),
                static function () use ($import): void {
                    $import()->check();
                },
                static function (string $runId) use ($queue, $scheduler): void {
                    $scheduler->runSoon($queue->enqueue(CloudFetchJob::TYPE, CloudFetchJob::payload($runId)));
                },
                static function () use ($jobs): bool {
                    $counts = $jobs->countByStatus(CloudFetchJob::TYPE);

                    return $counts[JobStatus::PENDING] + $counts[JobStatus::RUNNING] > 0;
                },
                $clock
            );
        };
    }

    /**
     * The import, built once on first use.
     *
     * @param Closure(): CloudExport $export   The export (the migration is built over it).
     * @param ImportingUsers         $users    Shared with the cloud sync's hooks.
     * @param int                    $batch    Documents per job (a test's small batches).
     * @param ExtensionRegistry|null $extensions The extensions, whose collections the package may bring back.
     * @return Closure(): CloudImport
     */
    public static function lazy(
        wpdb $db,
        TableRegistry $tables,
        OptionStore $options,
        SecretCipher $cipher,
        ClientId $clientId,
        CloudServices $cloud,
        Closure $export,
        JobQueue $queue,
        JobScheduler $scheduler,
        JobRepository $jobs,
        ObjectIdGenerator $ids,
        Clock $clock,
        ImportingUsers $users,
        int $batch = ImportSteps::BATCH,
        ?ExtensionRegistry $extensions = null
    ): Closure {
        $import = null;

        return static function () use (
            &$import,
            $db,
            $tables,
            $options,
            $cipher,
            $clientId,
            $cloud,
            $export,
            $queue,
            $scheduler,
            $jobs,
            $ids,
            $clock,
            $users,
            $batch,
            $extensions
        ): CloudImport {
            if ($import instanceof CloudImport) {
                return $import;
            }
            $storage = ExportStorage::forImports();
            $postConfig = new SitePostConfigStore($options);
            $steps = new ImportSteps(
                $storage,
                new TableWriter($db, $tables),
                new SettingsImport(new SiteSettingsStore($options, $cipher), $postConfig),
                $postConfig,
                new PostLinker($db, $tables, EnabledPostTypes::ofSite($options)),
                new ProfileLinker($db, $tables, $users),
                new CounterRecount($db, $tables, new CacheService(new WordPressObjectCache())),
                static fn (): CloudMigration => self::migration($cloud, $export, $db, $tables, $options),
                $cloud->mode(),
                $clock,
                $batch,
                $extensions
            );

            return $import = new CloudImport(
                new ImportRunStore($options),
                $steps,
                $storage,
                $cloud->mode(),
                $clientId,
                static fn (): bool => self::hasCommunityData($db, $tables),
                static fn (): bool => self::registrationOpen(),
                $queue,
                $scheduler,
                $jobs,
                new JobLogQuery($db, $tables),
                $ids,
                $clock,
                static fn (): int => (int) wp_max_upload_size()
            );
        };
    }
}
