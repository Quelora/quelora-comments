<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Cloud\Export;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\CloudExport;
use Quelora\Comments\Cloud\Export\ExportJob;
use Quelora\Comments\Cloud\Export\ExportRun;
use Quelora\Comments\Cloud\Export\ExportRunStore;
use Quelora\Comments\Cloud\Export\ExportServices;
use Quelora\Comments\Cloud\Export\ExportStorage;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Crypto\SecretCipher;
use Quelora\Comments\Infrastructure\Crypto\WordPressKeySource;
use Quelora\Comments\Infrastructure\Database\HookGuard;
use Quelora\Comments\Infrastructure\Database\SystemClock;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobScheduler;
use Quelora\Comments\Infrastructure\Jobs\JobSwitches;
use Quelora\Comments\Infrastructure\Settings\ClientId;
use Quelora\Comments\Infrastructure\Settings\OptionNames;
use Quelora\Comments\Infrastructure\Settings\WordPressOptionStore;
use Quelora\Comments\Tests\Integration\Api\Admin\AdminRoutesTestCase;
use ZipArchive;

/**
 * The export to Quelora Cloud (stage 5.6) through the loaded plugin: its admin routes, its job on the queue and its
 * files in the test site's uploads folder, removed after each test (the database is rolled back, files are not).
 */
abstract class ExportTestCase extends AdminRoutesTestCase
{
    /** Runs the queue of ownExport(). */
    protected ?JobRunner $runner = null;

    public function set_up(): void
    {
        parent::set_up();
        update_option(OptionNames::MODE, 'local');
        ExportStorage::forSite()->removeAll();
        $this->acceptCloudTerms();
    }

    public function tear_down(): void
    {
        ExportStorage::forSite()->removeAll();
        parent::tear_down();
    }

    /**
     * Starts an export as an administrator and runs the queue until it is done; returns the final state.
     *
     * @return array<string, mixed>
     */
    protected function exportAll(): array
    {
        $this->logIn('administrator');
        $started = $this->call('POST', '/cloud/export');
        $this->assertSame(202, $started->get_status(), (string) wp_json_encode($this->body($started)));

        return $this->runUntilSettled();
    }

    /**
     * Runs the queue, as WP-Cron does, until the export is no longer running.
     *
     * @return array<string, mixed>
     */
    protected function runUntilSettled(int $rounds = 20): array
    {
        $state = [];
        for ($round = 0; $round < $rounds; ++$round) {
            do_action(JobScheduler::RUN_HOOK);
            $state = $this->state();
            if ('running' !== $state['status']) {
                return $state;
            }
            $this->makeJobsDue();
        }
        $this->fail('The export did not settle: ' . wp_json_encode($state));
    }

    /**
     * GET /cloud/export's `export`.
     *
     * @return array<string, mixed>
     */
    protected function state(): array
    {
        $response = $this->call('GET', '/cloud/export');
        $this->assertSame(200, $response->get_status());

        return (array) $this->body($response)['export'];
    }

    /**
     * The package's files by name, read with PHP's own ZIP reader.
     *
     * @return array<string, string>
     */
    protected static function packageFiles(string $path): array
    {
        $zip = new ZipArchive();
        self::assertTrue(true === $zip->open($path, ZipArchive::CHECKCONS), 'The package is a valid ZIP.');
        $files = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $files[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $files;
    }

    /**
     * The path of the ready package (the download's own lookup).
     */
    protected static function packagePath(): string
    {
        $run = self::storedRun();
        self::assertNotNull($run);

        return ExportStorage::forSite()->path($run->directory, $run->file);
    }

    /**
     * The stored run.
     */
    protected static function storedRun(): ?ExportRun
    {
        return (new ExportRunStore(new WordPressOptionStore()))->load();
    }

    /**
     * An export of its own, wired as the plugin wires it but on a queue only its job type is registered on, with small
     * batches; `$this->runner` runs that queue.
     *
     * @param ExtensionPoints|null $points The extensions' collections (none by default).
     * @return Closure(): CloudExport
     */
    protected function ownExport(int $batch, ?ExtensionPoints $points = null): Closure
    {
        global $wpdb;
        $options = new WordPressOptionStore();
        $tables = new TableRegistry($wpdb->prefix);
        $clock = new SystemClock();
        $ids = ObjectIdGenerator::fromSystem();
        $rows = new JobRepository($wpdb, $tables);
        $registry = new JobRegistry();
        $queue = new JobQueue($rows, $registry, $ids, $clock);
        $this->runner = new JobRunner($rows, $registry, $clock);
        $guard = new HookGuard(
            static function (string $message): void {
            },
            static fn (): bool => false
        );
        $export = ExportServices::lazy(
            $wpdb,
            $tables,
            $options,
            new SecretCipher(new WordPressKeySource()),
            new ClientId($options),
            new CloudMode($options),
            $queue,
            new JobScheduler($this->runner, $queue, $guard, new JobSwitches($options)),
            $rows,
            $ids,
            $clock,
            $points ?? new ExtensionPoints(static function (string $message): void {
            }),
            null,
            'test',
            $batch
        );
        $registry->register(ExportJob::TYPE, new ExportJob($export));

        return $export;
    }

    /**
     * Retried jobs wait (backoff): moves them to now, as time passing would.
     */
    protected function makeJobsDue(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test moving the plugin's own queue forward in time.
        $wpdb->query($wpdb->prepare(
            "UPDATE %i SET run_after = %s, locked_until = NULL WHERE status = 'pending'",
            $wpdb->prefix . 'quelora_jobs',
            '2000-01-01 00:00:00.000'
        ));
    }
}
