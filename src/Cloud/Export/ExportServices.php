<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Export;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;
use Quelora\Comments\Infrastructure\Settings\Site\SiteSettingsStore;
use Quelora\Comments\Infrastructure\Settings\SiteDescription;
use wpdb;

/**
 * Builds the export (CloudExport) the first time a route, a job, the download or the expiry event needs it, so a page
 * view builds nothing and reads nothing for it (not even the uploads folder).
 */
final class ExportServices
{
    /** A folder of the package an extension may add files to (`gamification/assets/`). */
    private const FOLDER = '#^[a-z][a-z0-9_]{0,63}(?:/[a-z0-9_]{1,64}){0,3}/$#D';

    /** The single WP-Cron event that deletes a package once it is KEEP_MS old. */
    public const EXPIRE_HOOK = 'quelora_comments_export_expire';

    /**
     * The export, built once on first use.
     *
     * @param ExtensionPoints        $points     The enabled extensions' collections.
     * @param ExtensionRegistry|null $extensions The extensions, for the warning about data not in the package.
     * @param string                 $version    The plugin version (the manifest's generator).
     * @param int                    $batch      Documents per job (a test's small batches).
     * @return Closure(): CloudExport
     */
    public static function lazy(
        wpdb $db,
        TableRegistry $tables,
        OptionStore $options,
        SecretCipher $cipher,
        ClientId $clientId,
        CloudMode $mode,
        JobQueue $queue,
        JobScheduler $scheduler,
        JobRepository $jobs,
        ObjectIdGenerator $ids,
        Clock $clock,
        ExtensionPoints $points,
        ?ExtensionRegistry $extensions,
        string $version,
        int $batch = ExportSteps::BATCH
    ): Closure {
        $export = null;

        return static function () use (
            &$export,
            $db,
            $tables,
            $options,
            $cipher,
            $clientId,
            $mode,
            $queue,
            $scheduler,
            $jobs,
            $ids,
            $clock,
            $points,
            $extensions,
            $version,
            $batch
        ): CloudExport {
            if ($export instanceof CloudExport) {
                return $export;
            }
            $storage = ExportStorage::forSite();
            $postConfig = new SitePostConfigStore($options);
            $sources = static function () use ($db, $tables, $points, $postConfig): array {
                $all = CoreSources::all($db, $tables, static fn (): array => $postConfig->current());
                $taken = array_map(static fn (ExportSource $source): string => $source->collection(), $all);
                $folders = [];
                foreach ($points->exportSources() as $contributed) {
                    foreach ($contributed as $source) {
                        // A collection name is a file name of the package: lowercase, and used once; so is a folder.
                        $name = $source->collection();
                        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) || in_array($name, $taken, true)) {
                            continue;
                        }
                        if ($source instanceof ExportFiles) {
                            $folder = $source->directory();
                            if (1 !== preg_match(self::FOLDER, $folder) || in_array($folder, $folders, true)) {
                                continue;
                            }
                            $folders[] = $folder;
                        }
                        $all[] = $source;
                        $taken[] = $name;
                    }
                }

                return $all;
            };
            $description = new SiteDescription(
                $options,
                static fn (): string => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                static fn (): string => (string) wp_parse_url(home_url(), PHP_URL_HOST)
            );
            $steps = new ExportSteps(
                $storage,
                $sources,
                new ClientDocument(
                    new SiteSettingsStore($options, $cipher),
                    new SitePostConfigStore($options),
                    $description,
                    static fn (): string => home_url()
                ),
                new ZipWriter(),
                static fn (): array => [
                    'url' => home_url(),
                    'cid' => $clientId->current(),
                    'locale' => get_locale(),
                    'timezone' => wp_timezone_string(),
                ],
                $version,
                $clock,
                $batch
            );

            return $export = new CloudExport(
                new ExportRunStore($options),
                $steps,
                $storage,
                $sources,
                static fn (): array => self::missingExtensions($points, $extensions),
                $mode,
                $queue,
                $scheduler,
                $jobs,
                new JobLogQuery($db, $tables),
                $ids,
                $clock,
                static fn (): string => (string) wp_parse_url(home_url(), PHP_URL_HOST),
                static function (ExportRun $run): void {
                    if (null !== $run->finishedAt) {
                        wp_schedule_single_event(
                            intdiv($run->finishedAt + CloudExport::KEEP_MS, 1000) + 60,
                            self::EXPIRE_HOOK
                        );
                    }
                }
            );
        };
    }

    /**
     * A warning for each enabled extension that adds no collection to the package (gamification until task 7.9).
     *
     * @return list<string>
     */
    public static function missingExtensions(ExtensionPoints $points, ?ExtensionRegistry $extensions): array
    {
        if (null === $extensions) {
            return [];
        }
        $contributed = array_filter($points->exportSources(), static fn (array $sources): bool => [] !== $sources);
        $warnings = [];
        foreach (array_keys($extensions->known()) as $id) {
            if ($extensions->isEnabled($id) && !isset($contributed[$id])) {
                $warnings[] = "The data of the extension {$id} is not in this package: it stays on the site.";
            }
        }

        return $warnings;
    }
}
