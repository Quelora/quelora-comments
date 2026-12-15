<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Cli;

use Closure;
use Quelora\Comments\Cloud\CloudMode;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Cloud\Legal\CloudTermsRequired;
use Quelora\Comments\Cloud\Migration\CloudImportReport;
use Quelora\Comments\Cloud\Migration\CloudMigration;
use Quelora\Comments\Cloud\Migration\MigrationMessages;
use Quelora\Comments\Cloud\Migration\MigrationRefused;
use Quelora\Comments\Cloud\ModeSwitchFailure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Moves the site to Quelora Cloud and back: the same steps as the Cloud tab (specs/cloud-mode.md §6.5).
 *
 * 1. `start`: the site enters migrating mode; visitors and the admin keep using the site's own data.
 * 2. `export`: the package of the site's community data (`--wait` runs the job queue until it is done).
 * 3. `connect` (the connection string from an environment variable or standard input, never an argument) and
 *    `test`: the Cloud tab's Connect and Test connection, as the administrator given with WP-CLI's `--user`.
 * 4. `upload`: the package goes to Quelora Cloud and the cloud imports it (`--wait` runs the job queue until the
 *    cloud's import is over); its `done` is the hand-over. On a development site only, `package` prints the
 *    package's path for the cloud operator's loader and `handover --sha256=<sha256>` confirms what it loaded.
 * 5. `switch cloud`: once the checklist of `status` has no blocker; warnings need `--acknowledge=<code,...>`.
 *
 * Back: import a package exported from Quelora Cloud with `wp quelora-comments cloud-import`, which switches to local
 * mode at its end. Without one, `switch local --acknowledge=cloud_data_not_imported` restores the site's own data as
 * it was at the switch (what was written in Quelora Cloud since is not on the site). `cancel` gives up a move in
 * progress. Either way back queues the reconcile of the posts trashed or deleted in WordPress while the site was in
 * cloud mode (decision D157); `reconcile` runs it here at once. `recount` recomputes the counters of the site's own
 * tables, as an import's last step does.
 *
 * ## EXAMPLES
 *
 *     # The mode, the steps and the checklist.
 *     $ wp quelora-comments mode status
 *
 *     # Move to Quelora Cloud.
 *     $ wp quelora-comments mode start
 *     $ wp quelora-comments mode export --wait
 *     $ wp quelora-comments mode connect --user=admin < connection-string.txt
 *     $ wp quelora-comments mode test --user=admin
 *     $ wp quelora-comments mode upload --wait
 *     $ wp quelora-comments mode switch cloud
 *
 *     # Back to the site's own comments, with what was written in the cloud.
 *     $ wp quelora-comments cloud-import fetch --wait
 *     $ wp quelora-comments cloud-import confirm --wait
 *
 *     # Back to the site's own comments as they were at the switch.
 *     $ wp quelora-comments mode switch local --acknowledge=cloud_data_not_imported
 *
 *     # Trash the comments of the posts trashed or deleted in WordPress while in cloud mode, now.
 *     $ wp quelora-comments mode reconcile
 */
final class ModeCommand
{
    /** The command's name under `wp`. */
    public const NAME = 'quelora-comments mode';

    /** How long `export --wait` runs the queue before giving up, in seconds. */
    public const WAIT_SECONDS = 1800;

    /** Linked posts per batch of `reconcile`. */
    public const RECONCILE_BATCH = 100;

    /** @var Closure(): CloudMigration */
    private Closure $migration;

    /** @var Closure(string): void */
    private Closure $log;

    /** @var Closure(string): void */
    private Closure $success;

    /** @var Closure(string): void */
    private Closure $error;

    /** @var Closure(string): void */
    private Closure $warning;

    /** @var Closure(): void */
    private Closure $runQueue;

    /** @var Closure(): int */
    private Closure $clock;

    /** @var Closure(string, string, array<string, mixed>|null): array{0: int, 1: array<string, mixed>} */
    private Closure $admin;

    /** @var Closure(string|null): string */
    private Closure $input;

    /** @var (Closure(int, int): array{last: int, checked: int, trashed: int, unlinked: int, more: bool})|null */
    private ?Closure $reconcileBatch;

    /** @var (Closure(): void)|null Recomputes every counter of the site's own tables (CounterRecount). */
    private ?Closure $recount;

    /** @var Closure(): void */
    private Closure $pause;

    /**
     * @param CloudMode                 $mode      The site's mode.
     * @param Closure(): CloudMigration $migration Builds the migration (only when a subcommand needs it).
     * @param Closure(string): void     $log       Prints a line (WP_CLI::log).
     * @param Closure(string): void     $success   Prints the final line (WP_CLI::success).
     * @param Closure(string): void     $error     Prints an error and stops (WP_CLI::error).
     * @param Closure(string): void     $warning   Prints a warning (WP_CLI::warning).
     * @param Closure(): void           $runQueue  Runs the job queue once, as WP-Cron does.
     * @param Closure(): int            $clock     Unix time, for `--wait`'s limit.
     * @param Closure(string, string, array<string, mixed>|null): array{0: int, 1: array<string, mixed>} $admin
     *        Sends an admin API request (method, path under `/admin`, body) as WP-CLI's user; returns the status and
     *        the body.
     * @param Closure(string|null): string $input The value of an environment variable, or standard input for null.
     * @param (Closure(int, int): array{last: int, checked: int, trashed: int, unlinked: int, more: bool})|null $batch
     *        One batch of the reconcile of the posts trashed or deleted in cloud mode (PostReconciler::batch(), D157):
     *        the WordPress post id to continue after and the batch's size; null where it is not built.
     * @param (Closure(): void)|null $pause Waits a moment between two runs of the queue (`--wait`); half a second
     *        when null.
     */
    public function __construct(
        private CloudMode $mode,
        Closure $migration,
        Closure $log,
        Closure $success,
        Closure $error,
        Closure $warning,
        Closure $runQueue,
        Closure $clock,
        Closure $admin,
        Closure $input,
        ?Closure $batch = null,
        ?Closure $pause = null,
        ?Closure $recount = null
    ) {
        $this->migration = $migration;
        $this->log = $log;
        $this->success = $success;
        $this->error = $error;
        $this->warning = $warning;
        $this->runQueue = $runQueue;
        $this->clock = $clock;
        $this->admin = $admin;
        $this->input = $input;
        $this->reconcileBatch = $batch;
        $this->recount = $recount;
        $this->pause = $pause ?? static function (): void {
            usleep(500_000);
        };
    }

    /**
     * Prints the mode, the migration's steps, the export and the checklist of the switch to cloud mode.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function status(array $args, array $assocArgs): void
    {
        try {
            $migration = ($this->migration)()->describe();
        } catch (DatabaseError) {
            ($this->error)('The migration state cannot be read.');

            return;
        }
        $steps = array_map(
            static fn (array $step): string => $step['id'] . ' ' . $step['status'],
            $migration['steps']
        );
        ($this->log)('Steps: ' . implode(', ', $steps) . '.');
        $this->logExport($migration['export']);
        $this->logUpload($migration['upload'] ?? null);
        if (CloudMode::CLOUD === $migration['mode']) {
            foreach ($migration['switchToLocal']['warnings'] as $code) {
                ($this->log)('Switching back to local mode: ' . MigrationMessages::text($code));
            }
        } else {
            ($this->log)('Checklist of the switch to Quelora Cloud:');
            foreach ($migration['checks'] as $check) {
                $line = '  ' . $check['id'] . ': ' . $check['status'];
                if (null !== $check['code']) {
                    $line .= ' (' . $check['code'] . ') ' . MigrationMessages::text($check['code']);
                }
                if (CloudMigration::CLOUD_SKIPPED === $check['code']) {
                    $report = $migration['migration']['handover']['report'] ?? null;
                    $line .= ' ' . CloudImportReport::skippedText(
                        CloudImportReport::skipped(is_array($report) ? $report : [])
                    ) . '.';
                }
                ($this->log)($line);
            }
        }
        ($this->success)('Mode: ' . $migration['mode']);
    }

    /**
     * Starts a move to Quelora Cloud: the site enters migrating mode.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function start(array $args, array $assocArgs): void
    {
        if ($this->attempt(fn () => ($this->migration)()->start())) {
            ($this->success)('Mode: migrating. Export the site\'s data next.');
        }
    }

    /**
     * Exports the site's community data for the move.
     *
     * ## OPTIONS
     *
     * [--wait]
     * : Run the job queue here until the package is ready.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function export(array $args, array $assocArgs): void
    {
        if (!$this->attempt(fn () => ($this->migration)()->export())) {
            return;
        }
        if (!isset($assocArgs['wait'])) {
            ($this->success)('The export is queued. Follow it with `wp quelora-comments mode status`.');

            return;
        }
        $until = ($this->clock)() + self::WAIT_SECONDS;
        do {
            ($this->runQueue)();
            $export = ($this->migration)()->describe()['export'];
        } while ('running' === $export['status'] && ($this->clock)() < $until);
        $this->logExport($export);
        if ('done' === $export['status']) {
            ($this->success)('The package is ready. Connect and test the connection, then upload it.');

            return;
        }
        ($this->error)('The export did not finish: ' . (string) ($export['error'] ?? $export['status']));
    }

    /**
     * Uploads the migration's package to Quelora Cloud, which imports it; started again after it stopped, it goes on
     * from what the cloud holds. The cloud's import done is the hand-over.
     *
     * ## OPTIONS
     *
     * [--wait]
     * : Run the job queue here until the cloud's import is over.
     *
     * [--cancel=<import-id>]
     * : Cancel first another package's upload that holds Quelora Cloud (the id an upload stopped with
     * `import_running` prints).
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function upload(array $args, array $assocArgs): void
    {
        $cancel = isset($assocArgs['cancel']) ? (string) $assocArgs['cancel'] : null;
        if (!$this->attempt(fn () => ($this->migration)()->upload(0, $cancel))) {
            return;
        }
        if (!isset($assocArgs['wait'])) {
            ($this->success)('The upload is queued. Follow it with `wp quelora-comments mode status`.');

            return;
        }
        $until = ($this->clock)() + self::WAIT_SECONDS;
        do {
            ($this->runQueue)();
            try {
                $upload = ($this->migration)()->describe()['upload'] ?? null;
            } catch (DatabaseError) {
                ($this->error)('The migration state cannot be read.');

                return;
            }
            $running = is_array($upload) && 'running' === $upload['status'];
            if ($running) {
                ($this->pause)();
            }
        } while ($running && ($this->clock)() < $until);
        $this->logUpload($upload);
        if (is_array($upload) && 'done' === $upload['status']) {
            ($this->success)('Quelora Cloud imported the package. Switch to cloud mode next.');

            return;
        }
        $problem = is_array($upload['problem'] ?? null) ? $upload['problem'] : null;
        ($this->error)(
            'The upload did not finish: '
            . (null !== $problem
                ? $problem['code'] . ('' === $problem['message'] ? '' : ' (' . $problem['message'] . ')')
                : (string) ($upload['error'] ?? ($upload['status'] ?? 'unknown')))
        );
    }

    /**
     * Prints the path of the migration's package on this server, for the cloud operator's loader (development).
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function package(array $args, array $assocArgs): void
    {
        $path = ($this->migration)()->packagePath();
        if (null === $path) {
            ($this->error)(MigrationMessages::text(MigrationRefused::EXPORT_MISSING));

            return;
        }
        ($this->log)($path);
    }

    /**
     * Confirms that the cloud operator loaded the migration's package into Quelora Cloud by hand: the development
     * fallback of `upload` (a development site only, for a cloud without the migration routes).
     *
     * ## OPTIONS
     *
     * --sha256=<sha256>
     * : The package's SHA-256, as `status` prints it.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function handover(array $args, array $assocArgs): void
    {
        $sha256 = (string) ($assocArgs['sha256'] ?? '');
        if (1 !== preg_match('/^[0-9a-fA-F]{64}$/', $sha256)) {
            ($this->error)('Give the package\'s SHA-256 (64 hexadecimal characters) with --sha256.');

            return;
        }
        if ($this->attempt(fn () => ($this->migration)()->handOver($sha256, 0))) {
            ($this->success)('Hand-over confirmed. Switch to cloud mode next.');
        }
    }

    /**
     * Connects the site to Quelora Cloud, as the Cloud tab's Connect does.
     *
     * ## OPTIONS
     *
     * [--from-env=<name>]
     * : Read the connection string from this environment variable instead of standard input.
     *
     * [--dashboard-api-url=<url>]
     * : The cloud's dashboard API, when the connection string does not give it.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function connect(array $args, array $assocArgs): void
    {
        $string = trim(($this->input)(isset($assocArgs['from-env']) ? (string) $assocArgs['from-env'] : null));
        if ('' === $string) {
            ($this->error)('No connection string: give it on standard input or name its variable with --from-env.');

            return;
        }
        $body = ['connectionString' => $string];
        if (isset($assocArgs['dashboard-api-url'])) {
            $body['dashboardApiUrl'] = (string) $assocArgs['dashboard-api-url'];
        }
        $answer = $this->admin('POST', '/cloud/connect', $body);
        if (null === $answer) {
            return;
        }
        $settings = is_array($answer['cloudSettings'] ?? null) ? $answer['cloudSettings'] : [];
        if (true === ($answer['cidAdopted'] ?? false)) {
            ($this->log)('The site adopted the client id of the connection string.');
        }
        if (false === ($settings['applied'] ?? true)) {
            ($this->warning)(
                'Quelora Cloud did not take the login values (' . (string) ($settings['code'] ?? '')
                . '); the switch sets them again.'
            );
        }
        ($this->success)('Connected. Test the connection next: `wp quelora-comments mode test`.');
    }

    /**
     * Tests the connection to Quelora Cloud, as the Cloud tab's Test connection does.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function test(array $args, array $assocArgs): void
    {
        $answer = $this->admin('POST', '/cloud/test', null);
        if (null === $answer) {
            return;
        }
        $steps = is_array($answer['steps'] ?? null) ? $answer['steps'] : [];
        foreach ($steps as $step) {
            ($this->log)(sprintf('  %1$s: %2$s (%3$s)', $step['id'], $step['status'], $step['code']));
        }
        if (true === ($answer['success'] ?? false)) {
            ($this->success)('The connection works.');

            return;
        }
        $failed = array_values(array_map(
            static fn (array $step): string => (string) $step['id'],
            array_filter($steps, static fn (array $step): bool => 'fail' === $step['status'])
        ));
        if (['cors'] === $failed) {
            // As the checklist: the switch sets the site's origin in the cloud's CORS list.
            ($this->success)('The connection works; CORS is set by the switch to cloud mode.');

            return;
        }
        ($this->error)(
            'The connection test failed: `wp quelora-comments mode status` says whether it blocks the switch.'
        );
    }

    /**
     * Gives up a move to Quelora Cloud in progress: back to local mode.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function cancel(array $args, array $assocArgs): void
    {
        if ($this->attempt(fn () => ($this->migration)()->cancel())) {
            ($this->success)('Mode: local');
        }
    }

    /**
     * Switches the mode.
     *
     * ## OPTIONS
     *
     * <mode>
     * : The mode to switch to.
     * ---
     * options:
     *   - local
     *   - cloud
     * ---
     *
     * [--acknowledge=<codes>]
     * : The warnings accepted, comma-separated codes (as `status` prints them).
     *
     * @param array<int, string>    $args      The mode.
     * @param array<string, string> $assocArgs Options.
     */
    public function switch(array $args, array $assocArgs): void
    {
        $target = $args[0] ?? '';
        if (!in_array($target, [CloudMode::LOCAL, CloudMode::CLOUD], true)) {
            ($this->error)('The mode is local or cloud.');

            return;
        }
        $acknowledged = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($assocArgs['acknowledge'] ?? ''))
        )));
        $warnings = [];
        $done = $this->attempt(function () use ($target, $acknowledged, &$warnings): void {
            if (CloudMode::CLOUD === $target) {
                $warnings = ($this->migration)()->toCloud($acknowledged);
            } else {
                ($this->migration)()->toLocal($acknowledged);
            }
        });
        if (!$done) {
            return;
        }
        foreach ($warnings as $code) {
            ($this->warning)(MigrationMessages::text($code));
        }
        ($this->success)('Mode: ' . $this->mode->current());
    }

    /**
     * Reconciles the site's posts with WordPress now (decision D157): those trashed in WordPress while the site was in
     * cloud mode go to the trash, and those deleted there also lose their link, as in local mode. The switch back
     * queues the same work; running it again changes nothing.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function reconcile(array $args, array $assocArgs): void
    {
        if (null === $this->reconcileBatch) {
            ($this->error)('The reconcile is not available.');

            return;
        }
        if (CloudMode::CLOUD === $this->mode->current()) {
            ($this->error)('The site is in cloud mode: switch back to local mode first.');

            return;
        }
        $totals = ['checked' => 0, 'trashed' => 0, 'unlinked' => 0];
        $after = 0;
        try {
            do {
                $batch = ($this->reconcileBatch)($after, self::RECONCILE_BATCH);
                foreach ($totals as $key => $count) {
                    $totals[$key] = $count + $batch[$key];
                }
                $after = $batch['last'];
            } while ($batch['more']);
        } catch (DatabaseError) {
            ($this->error)('The site\'s data cannot be read or written.');

            return;
        }
        ($this->success)(sprintf(
            'Checked %1$d linked posts: %2$d moved to the trash, %3$d unlinked from deleted WordPress posts.',
            $totals['checked'],
            $totals['trashed'],
            $totals['unlinked']
        ));
    }

    /**
     * Recomputes the counters of the site's own tables from their rows (comments, likes and shares of posts and
     * comments, a profile's comments, followers and the rest), as the last step of an import does: after rows were
     * restored or removed by hand. Running it again changes nothing.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function recount(array $args, array $assocArgs): void
    {
        if (null === $this->recount) {
            ($this->error)('The recount is not available.');

            return;
        }
        if (CloudMode::CLOUD === $this->mode->current()) {
            ($this->error)(
                'The site is in cloud mode, so its own tables are not in use: switch back to local mode first.'
            );

            return;
        }
        try {
            ($this->recount)();
        } catch (DatabaseError) {
            ($this->error)('The site\'s data cannot be read or written.');

            return;
        }
        ($this->success)('The counters of the posts, comments and profiles are recomputed.');
    }

    /**
     * Runs an action; on a refusal prints why and returns false.
     */
    private function attempt(Closure $action): bool
    {
        try {
            $action();

            return true;
        } catch (MigrationRefused $refused) {
            $lines = array_map(
                static fn (string $code): string => $code . ': ' . MigrationMessages::text($code),
                $refused->codes
            );
            $hint = MigrationRefused::ACKNOWLEDGEMENT_NEEDED === $refused->reason
                ? ' Accept them with --acknowledge=' . implode(',', $refused->codes) . '.'
                : '';
            ($this->error)(
                MigrationMessages::text($refused->reason)
                . ([] === $lines ? '' : ' ' . implode(' ', $lines))
                . $hint
            );
        } catch (CloudTermsRequired) {
            ($this->error)(CloudTermsRequired::MESSAGE);
        } catch (ModeSwitchFailure $failure) {
            $detail = null === $failure->cloud ? '' : ' Code: ' . $failure->cloud->errorCode . '.';
            ($this->error)(MigrationMessages::text($failure->reason) . $detail);
        } catch (ExportRefused $refused) {
            ($this->error)(MigrationMessages::text($refused->reason));
        } catch (ExportFailure $failure) {
            ($this->error)($failure->getMessage());
        } catch (DatabaseError | UnknownJobType) {
            ($this->error)('The site\'s data cannot be read or the job cannot be queued.');
        }

        return false;
    }

    /**
     * Sends an admin API request; on an error answer prints it and returns null.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|null
     */
    private function admin(string $method, string $path, ?array $body): ?array
    {
        [$status, $answer] = ($this->admin)($method, $path, $body);
        if (401 === $status || 403 === $status) {
            ($this->error)('Run it as an administrator: add --user=<login>.');

            return null;
        }
        if ($status >= 300) {
            ($this->error)(sprintf('%1$s (%2$s)', $answer['error'] ?? 'Error ' . $status, $answer['code'] ?? $status));

            return null;
        }

        return $answer;
    }

    /**
     * Prints the upload's state and, once the cloud's import is done, its report.
     *
     * @param array<string, mixed>|null $upload CloudMigration::describe()'s `upload`.
     */
    private function logUpload(?array $upload): void
    {
        if (null === $upload) {
            return;
        }
        $cloud = is_array($upload['cloud'] ?? null) ? $upload['cloud'] : [];
        ($this->log)(sprintf(
            'Upload: %1$s, %2$d of %3$d bytes in Quelora Cloud%4$s.',
            (string) $upload['status'],
            (int) $upload['received'],
            (int) $upload['size'],
            isset($cloud['status']) ? ', cloud import ' . (string) $cloud['status']
                . (true === ($cloud['duplicate'] ?? false) ? ' (already imported)' : '') : ''
        ));
        $blocking = is_array($upload['blocking'] ?? null) ? $upload['blocking'] : null;
        if (null !== $blocking && 'import_running' === ($upload['problem']['code'] ?? null)) {
            ($this->warning)(sprintf(
                'Another package\'s upload holds Quelora Cloud (%1$s, %2$s, %3$d of %4$d bytes, last written %5$s).'
                . ' Cancel it and upload this one: `wp quelora-comments mode upload --cancel=%1$s`.',
                (string) $blocking['id'],
                (string) $blocking['status'],
                (int) $blocking['received'],
                (int) $blocking['size'],
                (string) ($blocking['updatedAt'] ?? 'unknown')
            ));
        }
        $report = is_array($upload['report'] ?? null) ? $upload['report'] : null;
        if (null !== $report) {
            foreach ((array) ($report['collections'] ?? []) as $name => $counts) {
                $counts = (array) $counts;
                ($this->log)(sprintf(
                    '  %1$s: %2$d inserted, %3$d updated, %4$d unchanged, %5$d removed, %6$d skipped.',
                    (string) $name,
                    (int) ($counts['inserted'] ?? 0),
                    (int) ($counts['updated'] ?? 0),
                    (int) ($counts['unchanged'] ?? 0),
                    (int) ($counts['removed'] ?? 0),
                    (int) ($counts['skipped'] ?? 0)
                ));
            }
            if ([] !== ($report['notImported'] ?? [])) {
                $missing = implode(', ', (array) $report['notImported']);
                ($this->warning)('Not imported by Quelora Cloud: ' . $missing . '.');
            }
            $skipped = CloudImportReport::skipped($report);
            if ($skipped['total'] > 0) {
                ($this->warning)(sprintf(
                    'Quelora Cloud skipped documents of the package, which are not in Quelora Cloud: %1$d in all, %2$s.'
                    . ' The switch asks to acknowledge it (cloud_skipped).',
                    $skipped['total'],
                    CloudImportReport::skippedText($skipped)
                ));
            }
            foreach ((array) ($report['warnings'] ?? []) as $text) {
                ($this->warning)('Quelora Cloud: ' . (string) $text);
            }
        }
    }

    /**
     * Prints the export's state and, once done, its package.
     *
     * @param array<string, mixed> $export CloudExport::describe().
     */
    private function logExport(array $export): void
    {
        $line = 'Export: ' . (string) $export['status'];
        if (is_array($export['progress'] ?? null)) {
            $line .= ' (' . $export['progress']['done'] . '/' . $export['progress']['total'] . ' steps)';
        }
        ($this->log)($line . '.');
        $package = $export['package'] ?? null;
        if (is_array($package)) {
            ($this->log)(sprintf(
                'Package: %1$s, %2$d bytes, SHA-256 %3$s, kept until %4$s.',
                (string) $package['file'],
                (int) $package['size'],
                (string) $package['sha256'],
                (string) $package['expiresAt']
            ));
        }
    }
}
