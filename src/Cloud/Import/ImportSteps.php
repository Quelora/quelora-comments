<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

use Closure;
use JsonException;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Cloud\Export\FileDigests;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationRefused;
use Quelora\Comments\Extensions\ExtensionFailure;
use Quelora\Comments\Extensions\ExtensionRegistry;
use Quelora\Comments\Extensions\PackageImporter;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\TableRegistry as T;
use Quelora\Comments\Infrastructure\Settings\Post\PostOverrides;
use Quelora\Comments\Infrastructure\Settings\Post\SitePostConfigStore;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reading the import's own extracted files line by line.

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages for JSON and logs, not HTML.

/**
 * Does one step of an import (ImportRun), so each `cloud-import` job stays short on any host and a step that fails
 * part-way is safe to run again (every write is keyed by `_id`; a cursor moves only after its batch is written).
 *
 * Checking (before the confirmation; nothing is written but files):
 * - `extract`: one file of the package per step, its SHA-256 and document count checked against the manifest; then
 *   the folders of files the extensions import (PackageImporter), a few files per step, each folder's count and the
 *   digest of its files' digests (FileDigests) checked.
 *
 * Importing, in this order (specs/migration-format.md "Import", steps 3–8):
 * - `settings`: client.json → the site's settings and post configuration (SettingsImport).
 * - `collections`: the collections in dependency order (ORDER), a batch of 1,000 documents per step. Relations the
 *   package holds in full (RELATIONS) are first cleared of the rows created up to the package's time whose profile
 *   (SCOPES) is one of the package's profiles, so a like removed in the cloud since the switch is removed here too,
 *   while a row written on the site after the package was made stays, and so do the rows of profiles the package
 *   does not hold (the cloud skipped them, or never had them: it removes by the same rule);
 *   `profilecomments` and `profilefollowings` are derived and not read.
 * - `extensions`: the collections of the extensions, known and on or off, that import some of the package's
 *   (PackageImporter): their migrations first, then their own steps until each is done.
 * - `entries`: report entries whose report gave way to the package's are removed.
 * - `link_posts`, `link_profiles`: links to WordPress posts and users (PostLinker, ProfileLinker).
 * - `counters`: the counters recomputed (CounterRecount).
 * - `imported`: the data is in; the migration records it (CloudMigration::recordImport()).
 * - `switch`: back to local mode, when the site is in cloud mode and the administrator did not ask to stay.
 * - `cleanup`: the extracted files (client.json holds provider keys in plain text) are removed.
 *
 * @phpstan-import-type Row from DocumentRows
 */
final class ImportSteps
{
    public const STEP_EXTRACT = 'extract';

    public const STEP_SETTINGS = 'settings';

    public const STEP_COLLECTIONS = 'collections';

    public const STEP_EXTENSIONS = 'extensions';

    public const STEP_ENTRIES = 'entries';

    public const STEP_LINK_POSTS = 'link_posts';

    public const STEP_LINK_PROFILES = 'link_profiles';

    public const STEP_COUNTERS = 'counters';

    public const STEP_IMPORTED = 'imported';

    public const STEP_SWITCH = 'switch';

    public const STEP_CLEANUP = 'cleanup';

    /** The uploaded package's file name in the run's folder. */
    public const PACKAGE = 'package.zip';

    /** The client file. */
    public const CLIENT = 'client.json';

    /** Documents per batch (specs/migration-format.md "Import", step 3). */
    public const BATCH = 1000;

    /** The collections the plugin imports, in dependency order, with their tables. */
    public const ORDER = [
        'profiles' => T::PROFILES,
        'posts' => T::POSTS,
        'comments' => T::COMMENTS,
        'profilelikes' => T::PROFILE_LIKES,
        'profilebookmarks' => T::PROFILE_BOOKMARKS,
        'profileshares' => T::PROFILE_SHARES,
        'profileblocks' => T::PROFILE_BLOCKS,
        'profilefollowers' => T::PROFILE_FOLLOWERS,
        'profilefollowrequests' => T::PROFILE_FOLLOW_REQUESTS,
        'reports' => T::REPORTS,
        'activities' => T::ACTIVITIES,
    ];

    /** Collections rebuilt from others (data-model.md §9): in a package, never imported. */
    public const DERIVED = ['profilecomments', 'profilefollowings'];

    /** The relations the package holds in full, replaced up to the package's time. */
    public const RELATIONS = [
        'profilelikes',
        'profilebookmarks',
        'profileshares',
        'profileblocks',
        'profilefollowers',
        'profilefollowrequests',
    ];

    /** Files of a folder extracted per step at most, and their bytes. */
    private const FOLDER_FILES = 25;

    private const FOLDER_BYTES = 67_108_864;

    /**
     * The columns that name a relation's profile: a local row created up to the package's time is replaced only when
     * one of them holds a profile of the package (the cloud's own rule, tenantImportService `removeStale`).
     */
    public const SCOPES = [
        'profilelikes' => ['profile_id'],
        'profilebookmarks' => ['profile_id'],
        'profileshares' => ['profile_id'],
        'profileblocks' => ['blocker_id'],
        'profilefollowers' => ['profile_id'],
        'profilefollowrequests' => ['profile_id', 'target_id'],
    ];

    /** Rows removed per step when a relation is cleared. */
    private const CLEAR = 5000;

    /** The package's profiles whose relations are cleared per step. */
    private const CLEAR_PROFILES = 500;

    /** WordPress posts walked per step. */
    private const LINK_POSTS = 1000;

    /** Profiles linked per step, and accounts created at most per step. */
    private const LINK_PROFILES = 100;

    private const MAX_CREATED = 25;

    /** Entries kept in each list of the report. */
    public const SAMPLE = 100;

    /** What references a post's `_id` (moved with it when a local post gives way to the package's). */
    private const POST_REFERENCES = [
        [T::COMMENTS, 'post'],
        [T::PROFILE_LIKES, 'fk_id', ['fk_type', 'post']],
        [T::PROFILE_BOOKMARKS, 'post_id'],
        [T::PROFILE_SHARES, 'post_id'],
        [T::REPORTS, 'context_id'],
        [T::ACTIVITIES, 'target_id', ['target_type', 'post']],
    ];

    /** What references a profile's `_id`. */
    private const PROFILE_REFERENCES = [
        [T::COMMENTS, 'profile_id'],
        [T::PROFILE_LIKES, 'profile_id'],
        [T::PROFILE_BOOKMARKS, 'profile_id'],
        [T::PROFILE_SHARES, 'profile_id'],
        [T::PROFILE_BLOCKS, 'blocker_id'],
        [T::PROFILE_BLOCKS, 'blocked_id'],
        [T::PROFILE_FOLLOWERS, 'profile_id'],
        [T::PROFILE_FOLLOWERS, 'follower_id'],
        [T::PROFILE_FOLLOW_REQUESTS, 'profile_id'],
        [T::PROFILE_FOLLOW_REQUESTS, 'target_id'],
        [T::REPORTS, 'reported_profile'],
        [T::REPORTS, 'target_id', ['target_type', 'profile']],
        [T::REPORT_ENTRIES, 'profile_id'],
        [T::ACTIVITIES, 'profile_id'],
        [T::ACTIVITIES, 'target_profile_id'],
        [T::ACTIVITIES, 'references_profileId'],
        [T::ACTIVITIES, 'target_id', ['target_type', 'profile']],
    ];

    /** @var Closure(): (CloudMigration|null) */
    private Closure $migration;

    /**
     * @param ExportStorage                $storage    The import's files.
     * @param TableWriter                  $writer     The writes.
     * @param SettingsImport               $settings   client.json → options.
     * @param SitePostConfigStore          $postConfig The site's post configuration (the posts' overrides).
     * @param PostLinker                   $posts      Posts → WordPress posts.
     * @param ProfileLinker                $profiles   Profiles → WordPress users.
     * @param CounterRecount               $counters   The counters.
     * @param Closure(): (CloudMigration|null) $migration The migration (the record and the switch); null in tests that
     *                                                 have none.
     * @param CloudMode                    $mode       The site's mode.
     * @param Clock                        $clock      Times.
     * @param int                          $batch      Documents per batch.
     * @param ExtensionRegistry|null       $extensions The extensions, on or off, whose collections are imported too
     *                                                 (PackageImporter); null for none.
     */
    public function __construct(
        private ExportStorage $storage,
        private TableWriter $writer,
        private SettingsImport $settings,
        private SitePostConfigStore $postConfig,
        private PostLinker $posts,
        private ProfileLinker $profiles,
        private CounterRecount $counters,
        Closure $migration,
        private CloudMode $mode,
        private Clock $clock,
        private int $batch = self::BATCH,
        private ?ExtensionRegistry $extensions = null
    ) {
        $this->migration = $migration;
    }

    /**
     * The files a check extracts: the collections the plugin and its extensions import that the package lists, then
     * client.json. The extensions' folders come after them (folders()).
     *
     * @return list<string>
     */
    public function files(PackageManifest $manifest): array
    {
        $files = [];
        foreach (array_keys(self::ORDER) as $name) {
            if (isset($manifest->collections[$name])) {
                $files[] = $manifest->collections[$name]['file'];
            }
        }
        foreach ($this->claimed() as $name => $kind) {
            if (PackageImporter::FILE === $kind && isset($manifest->collections[$name])) {
                $files[] = $manifest->collections[$name]['file'];
            }
        }
        if (null !== $manifest->client) {
            $files[] = self::CLIENT;
        }

        return $files;
    }

    /**
     * The folders of files the extensions import that the package lists.
     *
     * @return list<string>
     */
    public function folders(PackageManifest $manifest): array
    {
        $folders = [];
        foreach ($this->claimed() as $name => $kind) {
            if (PackageImporter::DIRECTORY === $kind && isset($manifest->directories[$name])) {
                $folders[] = $name;
            }
        }

        return $folders;
    }

    /**
     * The package's collections and folders that neither the plugin nor an extension imports (derived ones aside):
     * left behind, and said so.
     *
     * @return list<string>
     */
    public function notImported(PackageManifest $manifest): array
    {
        $claimed = $this->claimed();

        return array_values(array_filter(
            array_merge(array_keys($manifest->collections), array_keys($manifest->directories)),
            static fn (string $name): bool => !isset(self::ORDER[$name]) && !in_array($name, self::DERIVED, true)
                && !isset($claimed[$name])
        ));
    }

    /**
     * The working list of an extracted folder: each file's digest and name in the package, in name order; the
     * file at position N is folderFile(N).
     *
     * @return list<array{0: string, 1: string}>
     * @throws ExportFailure
     */
    public static function folderList(ExportStorage $storage, string $directory, string $collection): array
    {
        $files = [];
        foreach (explode("\n", (string) $storage->read($directory, $collection . '.list')) as $line) {
            $parts = explode(' ', $line, 2);
            if (2 === count($parts)) {
                $files[] = [$parts[0], $parts[1]];
            }
        }

        return $files;
    }

    /**
     * The name an extracted file of a folder takes in the import's storage.
     */
    public static function folderFile(string $collection, int $index): string
    {
        return $collection . '.' . $index;
    }

    /**
     * The collections the known extensions import, by name, each PackageImporter::FILE or DIRECTORY: the first
     * extension to name a collection takes it, and the plugin's own names are never an extension's.
     *
     * @return array<string, string>
     */
    private function claimed(): array
    {
        $claimed = [];
        foreach ($this->importers() as $importer) {
            foreach ($importer->packageCollections() as $name => $kind) {
                $taken = isset($claimed[$name]) || isset(self::ORDER[$name]) || in_array($name, self::DERIVED, true);
                if (!$taken && in_array($kind, [PackageImporter::FILE, PackageImporter::DIRECTORY], true)) {
                    $claimed[$name] = $kind;
                }
            }
        }

        return $claimed;
    }

    /**
     * The known extensions that import collections, by id.
     *
     * @return array<string, PackageImporter>
     */
    private function importers(): array
    {
        $importers = [];
        foreach (null === $this->extensions ? [] : $this->extensions->known() as $id => $extension) {
            if ($extension instanceof PackageImporter) {
                $importers[$id] = $extension;
            }
        }

        return $importers;
    }

    /**
     * The importers with a collection or folder in the package, in order.
     *
     * @return list<array{0: string, 1: PackageImporter}>
     */
    private function importersOf(?PackageManifest $manifest): array
    {
        if (null === $manifest) {
            return [];
        }
        $claimed = $this->claimed();
        $found = [];
        foreach ($this->importers() as $id => $importer) {
            foreach (array_keys($importer->packageCollections()) as $name) {
                $listed = isset($manifest->collections[$name]) || isset($manifest->directories[$name]);
                if ($listed && isset($claimed[$name])) {
                    $found[] = [$id, $importer];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The steps of the import, for the progress: the batches of each collection, the clearing of each relation,
     * one per thousand posts and per hundred profiles to link, the recount passes and the fixed steps.
     */
    public function total(ImportRun $run): int
    {
        $manifest = $run->manifest;
        if (null === $manifest) {
            return 1;
        }
        $total = count($this->files($manifest));
        foreach ($this->folders($manifest) as $name) {
            $total += 2 * max(1, (int) ceil($manifest->directories[$name]['count'] / self::FOLDER_FILES));
        }
        foreach ($this->claimed() as $name => $kind) {
            if (PackageImporter::FILE === $kind && isset($manifest->collections[$name])) {
                $total += max(1, (int) ceil($manifest->collections[$name]['count'] / max(1, $this->batch)));
            }
        }
        $total += 3 * count($this->importersOf($manifest));
        foreach (array_keys(self::ORDER) as $name) {
            $count = $manifest->collections[$name]['count'] ?? null;
            if (null !== $count) {
                $total += max(1, (int) ceil($count / max(1, $this->batch)))
                    + (in_array($name, self::RELATIONS, true) ? 1 : 0);
            }
        }
        $profiles = $manifest->collections['profiles']['count'] ?? 0;
        $posts = $manifest->collections['posts']['count'] ?? 0;

        return $total + 7 + (int) ceil($posts / self::LINK_POSTS) + (int) ceil($profiles / self::LINK_PROFILES)
            + 3 * max(1, (int) ceil(max($posts, $profiles) / self::BATCH));
    }

    /**
     * Does the run's next step and records it in the run.
     *
     * @throws InvalidPackage When a file does not match the manifest (the run is then refused).
     * @throws ExportFailure  When a file cannot be read or removed.
     * @throws DatabaseError
     * @throws JsonException
     */
    public function step(ImportRun $run): void
    {
        switch ($run->step) {
            case self::STEP_EXTRACT:
                $this->extract($run);
                break;
            case self::STEP_SETTINGS:
                $this->settings($run);
                break;
            case self::STEP_COLLECTIONS:
                $this->collection($run);
                break;
            case self::STEP_EXTENSIONS:
                $this->extensions($run);
                break;
            case self::STEP_ENTRIES:
                $this->writer->deleteOrphans(T::REPORT_ENTRIES, 'report_id', T::REPORTS);
                $this->next($run, self::STEP_LINK_POSTS, '0');
                break;
            case self::STEP_LINK_POSTS:
                $this->linkPosts($run);
                break;
            case self::STEP_LINK_PROFILES:
                $this->linkProfiles($run);
                break;
            case self::STEP_COUNTERS:
                $this->recount($run);
                break;
            case self::STEP_IMPORTED:
                $run->importedAt = $this->clock->milliseconds();
                ($this->migration)()?->recordImport($run->id, (int) $run->manifest?->createdAt);
                $this->next($run, self::STEP_SWITCH);
                break;
            case self::STEP_SWITCH:
                $this->switchBack($run);
                break;
            case self::STEP_CLEANUP:
                $this->storage->remove($run->directory);
                $run->status = ImportRun::DONE;
                $run->step = 'done';
                $run->finishedAt = $this->clock->milliseconds();
                break;
            default:
                return;
        }
        ++$run->stepsDone;
    }

    /**
     * Extracts the next file and checks it; after the last one, the package's ZIP goes and the run is ready.
     *
     * @throws InvalidPackage
     * @throws ExportFailure
     */
    private function extract(ImportRun $run): void
    {
        $manifest = $run->manifest;
        if (null === $manifest) {
            throw new InvalidPackage('invalid_manifest', 'The package has no manifest.');
        }
        $files = $this->files($manifest);
        $folders = $this->folders($manifest);
        $file = $files[$run->index] ?? null;
        $folder = null === $file ? ($folders[$run->index - count($files)] ?? null) : null;
        if (null !== $folder) {
            if (!$this->extractFolder($run, $manifest, $folder)) {
                return;
            }
            ++$run->index;
            $run->cursor = '';
            if ($run->index < count($files) + count($folders)) {
                return;
            }
        } elseif (null !== $file) {
            $zip = new ZipReader($this->storage->path($run->directory, self::PACKAGE));
            $result = $zip->extract($file, $this->storage->path($run->directory, $file));
            if (self::CLIENT === $file) {
                $expected = (string) $manifest->client['sha256'];
            } else {
                $entry = $manifest->collections[substr($file, 0, -6)];
                $expected = $entry['sha256'];
                if ($result['lines'] !== $entry['count']) {
                    throw new InvalidPackage(
                        'count',
                        sprintf(
                            '%1$s holds %2$d documents, the manifest says %3$d.',
                            $file,
                            $result['lines'],
                            $entry['count']
                        )
                    );
                }
            }
            if (!hash_equals($expected, $result['sha256'])) {
                throw new InvalidPackage('checksum', "{$file} does not match the manifest's SHA-256.");
            }
            ++$run->index;
            if ($run->index < count($files) + count($folders)) {
                return;
            }
        }
        $this->storage->delete($run->directory, self::PACKAGE);
        $run->status = ImportRun::READY;
        $run->step = '';
        $run->index = 0;
    }

    /**
     * Extracts the next files of a folder (FOLDER_FILES or FOLDER_BYTES at most) as `<collection>.<N>`, listing
     * each one's digest and name; returns whether the folder is complete, its count and digest checked. The cursor is
     * `<files extracted>:<bytes of the list>`, so a step retried after a failure part-way writes the same list again.
     *
     * @throws InvalidPackage When the folder does not match the manifest.
     * @throws ExportFailure
     */
    private function extractFolder(ImportRun $run, PackageManifest $manifest, string $collection): bool
    {
        $entry = $manifest->directories[$collection];
        $zip = new ZipReader($this->storage->path($run->directory, self::PACKAGE));
        $names = [];
        foreach (array_keys($zip->entries()) as $name) {
            $name = (string) $name;
            $rest = str_starts_with($name, $entry['dir']) ? substr($name, strlen($entry['dir'])) : '';
            if ('' !== $rest && 1 !== preg_match('#[/\r\n]#', $rest)) {
                $names[] = $rest;
            }
        }
        sort($names, SORT_STRING);
        if (count($names) !== $entry['count']) {
            throw new InvalidPackage(
                'count',
                sprintf('%1$s holds %2$d files, the manifest says %3$d.', $entry['dir'], count($names), $entry['count'])
            );
        }
        $cursor = explode(':', '' === $run->cursor ? '0:0' : $run->cursor);
        $done = (int) $cursor[0];
        $bytes = (int) ($cursor[1] ?? 0);
        $lines = '';
        $read = 0;
        $index = $done;
        while ($index < count($names) && $index - $done < self::FOLDER_FILES && $read < self::FOLDER_BYTES) {
            $result = $zip->extract(
                $entry['dir'] . $names[$index],
                $this->storage->path($run->directory, self::folderFile($collection, $index))
            );
            $lines .= $result['sha256'] . ' ' . $names[$index] . "\n";
            $read += $result['bytes'];
            ++$index;
        }
        $bytes = $this->storage->append($run->directory, $collection . '.list', $bytes, $lines);
        $run->cursor = $index . ':' . $bytes;
        if ($index < count($names)) {
            return false;
        }
        $digests = array_column(self::folderList($this->storage, $run->directory, $collection), 0);
        if (!hash_equals($entry['sha256'], FileDigests::of($digests))) {
            throw new InvalidPackage('checksum', "{$entry['dir']} does not match the manifest's SHA-256.");
        }

        return true;
    }

    /**
     * One step of the extensions' imports: an extension's migrations, then its own steps until it is done.
     *
     * @throws ExtensionFailure When its migrations cannot run now (the job is retried).
     */
    private function extensions(ImportRun $run): void
    {
        $current = $this->importersOf($run->manifest)[$run->index] ?? null;
        if (null === $current || null === $this->extensions) {
            $this->next($run, self::STEP_ENTRIES);
            return;
        }
        [$id, $importer] = $current;
        $registry = $this->extensions;
        if ('' === $run->phase) {
            // Its tables, whether or not it is on: the package may bring the data of an extension never turned on.
            $registry->prepare($id);
            $run->phase = 'import';
            $run->extensionState = [];
            return;
        }
        $package = new ImportedPackage($this->storage, $run, static function () use ($registry, $id): void {
            $registry->enable($id);
        });
        $state = $importer->importStep($package, $run->extensionState);
        if (null !== $state) {
            $run->extensionState = $state;
            return;
        }
        ++$run->index;
        $run->phase = '';
        $run->extensionState = [];
    }

    /**
     * client.json → the site's settings.
     *
     * @throws ExportFailure
     */
    private function settings(ImportRun $run): void
    {
        $result = ['config' => false, 'postConfig' => false, 'errors' => [], 'ignored' => []];
        if (null !== $run->manifest?->client) {
            $client = json_decode((string) $this->storage->read($run->directory, self::CLIENT), true);
            if (is_array($client)) {
                $result = $this->settings->apply($client);
            } else {
                $result['errors'][] = 'client.json is not an object.';
            }
        }
        $run->report['settings'] = $result;
        $this->next($run, self::STEP_COLLECTIONS);
    }

    /**
     * One step of the current collection: clear (a relation), or the next batch of documents.
     *
     * @throws ExportFailure
     * @throws DatabaseError
     * @throws JsonException
     */
    private function collection(ImportRun $run): void
    {
        $names = array_keys(self::ORDER);
        $name = $names[$run->index] ?? null;
        if (null === $name) {
            $this->next($run, self::STEP_EXTENSIONS);
            return;
        }
        $entry = $run->manifest?->collections[$name] ?? null;
        if (null === $entry) {
            $this->nextCollection($run);
            return;
        }
        $relation = in_array($name, self::RELATIONS, true);
        if ($relation && '' === $run->phase) {
            $run->phase = 'clear';
        }
        if ('clear' === $run->phase) {
            if ($this->clear($run, $name)) {
                $run->phase = 'load';
                $run->cursor = '0';
            }
            return;
        }
        $read = $this->lines($run->directory, $entry['file'], (int) $run->cursor, $this->batch);
        $this->load($run, $name, $read['lines']);
        $run->cursor = (string) $read['next'];
        if ($read['eof']) {
            $this->nextCollection($run);
        }
    }

    /**
     * One step of a relation's clearing: the rows created up to the package's time of the next profiles of the
     * package's `profiles` file (the cursor walks that file); true once every profile is walked. A step that removes
     * as many rows as it may stays on the same profiles.
     *
     * @throws ExportFailure
     * @throws DatabaseError
     */
    private function clear(ImportRun $run, string $name): bool
    {
        $profiles = $run->manifest?->collections['profiles'] ?? null;
        if (null === $profiles) {
            return true;
        }
        $read = $this->lines($run->directory, $profiles['file'], (int) $run->cursor, self::CLEAR_PROFILES);
        $ids = [];
        foreach ($read['lines'] as $line) {
            $id = self::idOf($line);
            if (null !== $id) {
                $ids[] = $id;
            }
        }
        $time = SqlDateTime::fromMilliseconds((int) $run->manifest->createdAt);
        $scope = self::SCOPES[$name] ?? ['profile_id'];
        if ($this->writer->deleteCreatedUpTo(self::ORDER[$name], $time, $scope, $ids, self::CLEAR) >= self::CLEAR) {
            return false;
        }
        if ($read['eof']) {
            return true;
        }
        $run->cursor = (string) $read['next'];

        return false;
    }

    /**
     * Maps and writes a batch of one collection, reporting the documents it skips.
     *
     * @param list<string> $lines
     * @throws DatabaseError
     */
    private function load(ImportRun $run, string $name, array $lines): void
    {
        $stats = $run->report['collections'][$name] ?? ['read' => 0, 'imported' => 0, 'skipped' => 0];
        $rows = new DocumentRows(SqlDateTime::fromMilliseconds($this->clock->milliseconds()));
        $mapped = [];
        foreach ($lines as $line) {
            ++$stats['read'];
            $number = $stats['read'];
            try {
                $document = ImportJson::document($line);
                $mapped[] = ['line' => $number, 'value' => $this->map($rows, $name, $document)];
            } catch (SkippedDocument $skipped) {
                $this->skip($run, $name, $number, self::idOf($line), $skipped->getMessage());
                ++$stats['skipped'];
            }
        }
        $written = $this->write($run, $name, $mapped);
        $stats['imported'] += $written;
        $stats['skipped'] += count($mapped) - $written;
        $run->report['collections'][$name] = $stats;
    }

    /**
     * The row (and child rows) of a document.
     *
     * @param array<string, mixed> $document
     * @return array{row: Row, children: list<Row>, config?: mixed}
     * @throws SkippedDocument
     */
    private function map(DocumentRows $rows, string $name, array $document): array
    {
        switch ($name) {
            case 'profiles':
                return ['row' => $rows->profile($document), 'children' => []];
            case 'posts':
                $post = $rows->post($document);

                return ['row' => $post['row'], 'children' => [], 'config' => $post['config']];
            case 'comments':
                return $rows->comment($document);
            case 'profilelikes':
                return ['row' => $rows->like($document), 'children' => []];
            case 'profilebookmarks':
            case 'profileshares':
                return ['row' => $rows->postRelation($document), 'children' => []];
            case 'profileblocks':
                return ['row' => $rows->block($document), 'children' => []];
            case 'profilefollowers':
                return ['row' => $rows->follower($document), 'children' => []];
            case 'profilefollowrequests':
                return ['row' => $rows->followRequest($document), 'children' => []];
            case 'reports':
                return $rows->report($document);
            default:
                return ['row' => $rows->activity($document), 'children' => []];
        }
    }

    /**
     * Writes a batch; returns how many documents were written (the others are reported as skipped).
     *
     * @param list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}> $mapped
     * @throws DatabaseError
     */
    private function write(ImportRun $run, string $name, array $mapped): int
    {
        if ([] === $mapped) {
            return 0;
        }
        if ('posts' === $name) {
            $site = $this->postConfig->current();
            foreach ($mapped as $index => $item) {
                $config = $item['value']['config'] ?? null;
                // The post's own overrides of the site's configuration (D71): the cloud stores whole trees, and a
                // value equal to what the post would inherit stays inherited.
                $overrides = PostOverrides::afterSave($site, [], is_array($config) ? $config : []);
                $mapped[$index]['value']['row']['config'] = [] === $overrides
                    ? '{}'
                    : (string) wp_json_encode($overrides, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $mapped = $this->giveWay($run, $name, $mapped, 'entity', T::POSTS, self::POST_REFERENCES);
        } elseif ('profiles' === $name) {
            $mapped = $this->giveWay($run, $name, $mapped, 'author', T::PROFILES, self::PROFILE_REFERENCES);
            $mapped = $this->namesFree($run, $mapped);
        }
        $rows = array_map(static fn (array $item): array => $item['value']['row'], $mapped);
        $children = array_merge(...array_map(static fn (array $item): array => $item['value']['children'], $mapped));
        $ids = array_map(static fn (array $row): string => (string) $row['_id'], $rows);
        switch ($name) {
            case 'posts':
            case 'profiles':
                $this->writer->upsert(self::ORDER[$name], $rows);
                break;
            case 'comments':
                $this->writer->upsert(T::COMMENTS, $rows, [], [
                    // D77: hidden on the site, a comment keeps who hid it; hidden in the cloud, it is its author's.
                    'hidden_by' => "IF(VALUES(visible) = 1, NULL, COALESCE(hidden_by, 'author'))",
                ]);
                $this->writer->deleteWhereIn(T::COMMENT_TRANSLATES, 'comment_id', $ids);
                $this->writer->replace(T::COMMENT_TRANSLATES, $children);
                break;
            case 'reports':
                $this->writer->replace(T::REPORTS, $rows);
                $this->writer->deleteWhereIn(T::REPORT_ENTRIES, 'report_id', $ids);
                $this->writer->replace(T::REPORT_ENTRIES, $children);
                break;
            default:
                $this->writer->replace(self::ORDER[$name], $rows);
        }

        return count($rows);
    }

    /**
     * A local row that holds a document's unique value (`entity` of a post, `author` of a profile) under another
     * `_id` is the same post or member: it moves to the package's `_id`, with every reference to it, so the
     * package's identifiers win (identifiers.md) and the site's own rows keep pointing at it. A post the entity map
     * created in cloud mode is the usual case. When the package's `_id` is itself taken, the document is skipped.
     *
     * @param list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}> $mapped
     * @param list<array{0: string, 1: string, 2?: array{0: string, 1: string}}> $references
     * @return list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}>
     * @throws DatabaseError
     */
    private function giveWay(
        ImportRun $run,
        string $name,
        array $mapped,
        string $unique,
        string $base,
        array $references
    ): array {
        $byValue = [];
        foreach ($mapped as $item) {
            $byValue[(string) $item['value']['row'][$unique]] = (string) $item['value']['row']['_id'];
        }
        $moves = [];
        foreach ($this->writer->rowsWhereIn($base, $unique, array_keys($byValue), ['_id', $unique]) as $local) {
            $target = $byValue[(string) $local[$unique]] ?? null;
            if (null !== $target && $target !== $local['_id']) {
                $moves[(string) $local['_id']] = $target;
            }
        }
        if ([] === $moves) {
            return $mapped;
        }
        $held = array_flip(array_map(
            static fn (array $row): string => (string) $row['_id'],
            $this->writer->rowsWhereIn($base, '_id', array_values($moves), ['_id'])
        ));
        $refused = [];
        foreach ($moves as $from => $to) {
            if (isset($held[$to])) {
                $refused[$to] = true;
                continue;
            }
            $this->writer->rekey($base, $from, $to, $references);
        }

        return $this->without($run, $name, $mapped, $refused, "{$unique} held by another {$name} row on the site");
    }

    /**
     * Profiles whose `name` another local profile holds are skipped (names are unique on the site).
     *
     * @param list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}> $mapped
     * @return list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}>
     * @throws DatabaseError
     */
    private function namesFree(ImportRun $run, array $mapped): array
    {
        $byName = [];
        foreach ($mapped as $item) {
            $byName[(string) $item['value']['row']['name']] = (string) $item['value']['row']['_id'];
        }
        $refused = [];
        foreach ($this->writer->rowsWhereIn(T::PROFILES, 'name', array_keys($byName), ['_id', 'name']) as $local) {
            $id = $byName[(string) $local['name']] ?? null;
            if (null !== $id && $id !== $local['_id']) {
                $refused[$id] = true;
            }
        }

        return $this->without($run, 'profiles', $mapped, $refused, 'name held by another profile on the site');
    }

    /**
     * The batch without the refused documents, each reported.
     *
     * @param list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}> $mapped
     * @param array<string, true> $refused By `_id`.
     * @return list<array{line: int, value: array{row: Row, children: list<Row>, config?: mixed}}>
     */
    private function without(ImportRun $run, string $name, array $mapped, array $refused, string $reason): array
    {
        if ([] === $refused) {
            return $mapped;
        }
        $kept = [];
        foreach ($mapped as $item) {
            $id = (string) $item['value']['row']['_id'];
            if (isset($refused[$id])) {
                $this->skip($run, $name, $item['line'], $id, $reason);
            } else {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * One step of the walk over WordPress posts; after the last, the posts left without one go to the report.
     *
     * @throws DatabaseError
     */
    private function linkPosts(ImportRun $run): void
    {
        $result = $this->posts->batch((int) $run->cursor, self::LINK_POSTS);
        $report = $run->report['posts'] ?? ['linked' => 0, 'unlinked' => 0, 'sample' => []];
        $report['linked'] += $result['linked'];
        $run->cursor = (string) $result['last'];
        if (!$result['more']) {
            $unlinked = $this->posts->unlinked(self::SAMPLE);
            $report['unlinked'] = $unlinked['count'];
            $report['sample'] = $unlinked['sample'];
            $this->next($run, self::STEP_LINK_PROFILES, '0');
        }
        $run->report['posts'] = $report;
    }

    /**
     * One step of the profiles' links, in the package's order.
     *
     * @throws ExportFailure
     * @throws DatabaseError
     */
    private function linkProfiles(ImportRun $run): void
    {
        $entry = $run->manifest?->collections['profiles'] ?? null;
        if (null === $entry) {
            $this->next($run, self::STEP_COUNTERS, '', CounterRecount::POSTS);
            return;
        }
        $read = $this->lines($run->directory, $entry['file'], (int) $run->cursor, self::LINK_PROFILES);
        $ids = [];
        foreach ($read['lines'] as $line) {
            $ids[] = self::idOf($line) ?? '';
        }
        $create = ImportRun::USERS_CREATE === ($run->options['users'] ?? ImportRun::USERS_UNLINKED);
        $result = $this->profiles->link($ids, $create, self::MAX_CREATED);
        $report = $run->report['profiles'] ?? ['outcomes' => [], 'unlinked' => 0, 'sample' => []];
        foreach ($result['outcomes'] as $outcome) {
            $report['outcomes'][$outcome['outcome']] = ($report['outcomes'][$outcome['outcome']] ?? 0) + 1;
            $linked = in_array(
                $outcome['outcome'],
                [ProfileLinker::LINKED, ProfileLinker::BY_AUTHOR, ProfileLinker::BY_EMAIL, ProfileLinker::CREATED],
                true
            );
            if (!$linked) {
                ++$report['unlinked'];
                if (count($report['sample']) < self::SAMPLE) {
                    $report['sample'][] = $outcome;
                }
            }
        }
        $run->report['profiles'] = $report;
        $run->cursor = (string) ($read['ends'][$result['processed'] - 1] ?? (int) $run->cursor);
        if ($result['processed'] >= count($read['lines']) && $read['eof']) {
            $this->next($run, self::STEP_COUNTERS, '', CounterRecount::POSTS);
        }
    }

    /**
     * One batch of the current recount pass.
     *
     * @throws DatabaseError
     */
    private function recount(ImportRun $run): void
    {
        $result = $this->counters->batch($run->phase, $run->cursor, self::BATCH);
        $run->cursor = $result['last'];
        if ($result['more']) {
            return;
        }
        $passes = CounterRecount::PASSES;
        $at = array_search($run->phase, $passes, true);
        $following = false === $at ? null : ($passes[$at + 1] ?? null);
        if (null === $following) {
            $this->next($run, self::STEP_IMPORTED);
            return;
        }
        $run->phase = $following;
        $run->cursor = '';
    }

    /**
     * Back to local mode (spec step 7), unless the site is not in cloud mode or the administrator asked to stay.
     */
    private function switchBack(ImportRun $run): void
    {
        $switched = false;
        $error = null;
        if (true === ($run->options['switch'] ?? true) && CloudMode::CLOUD === $this->mode->current()) {
            $migration = ($this->migration)();
            try {
                if (null !== $migration) {
                    $migration->toLocal([]);
                    $switched = true;
                }
            } catch (MigrationRefused $refused) {
                $error = $refused->reason . ([] === $refused->codes ? '' : ': ' . implode(', ', $refused->codes));
            }
        }
        $run->report['switched'] = $switched;
        $run->report['switchError'] = $error;
        $this->next($run, self::STEP_CLEANUP);
    }

    /**
     * Moves the run to a step.
     */
    private function next(ImportRun $run, string $step, string $cursor = '', string $phase = ''): void
    {
        $run->step = $step;
        $run->index = 0;
        $run->phase = $phase;
        $run->cursor = $cursor;
    }

    private function nextCollection(ImportRun $run): void
    {
        ++$run->index;
        $run->phase = '';
        $run->cursor = '';
    }

    /**
     * Records a skipped document (the first ones by name, all of them by count).
     */
    private function skip(ImportRun $run, string $collection, int $line, ?string $id, string $reason): void
    {
        $skipped = $run->report['skipped'] ?? [];
        if (count($skipped) < self::SAMPLE) {
            $skipped[] = ['collection' => $collection, 'line' => $line, 'id' => $id, 'reason' => $reason];
        }
        $run->report['skipped'] = $skipped;
    }

    /**
     * Up to `$max` lines of a file from a byte offset: the lines, the offset after each, the offset to continue from
     * and whether the file ends there.
     *
     * @return array{lines: list<string>, ends: list<int>, next: int, eof: bool}
     * @throws ExportFailure
     */
    private function lines(string $directory, string $file, int $offset, int $max): array
    {
        return ImportedPackage::read($this->storage->path($directory, $file), $offset, $max);
    }

    /**
     * The `_id` of a document's line, when it can be read.
     */
    private static function idOf(string $line): ?string
    {
        $value = json_decode($line, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($value)) {
            return null;
        }
        try {
            return ImportJson::oid($value['_id'] ?? null, '_id');
        } catch (SkippedDocument) {
            return null;
        }
    }
}
