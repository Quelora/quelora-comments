<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Cli;

use Closure;
use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Import\CloudFetch;
use Quelora\Comments\Cloud\Import\CloudImport;
use Quelora\Comments\Cloud\Import\ImportRefused;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Imports a package exported from Quelora Cloud: the site's way back from cloud mode (specs/cloud-mode.md §6.5;
 * specs/migration-format.md "Import"). The same steps as the Cloud tab:
 *
 * 1. `fetch` (cloud mode): Quelora Cloud makes the site's package and the site downloads it into the plugin's
 *    protected import folder, verifies its SHA-256 and checks it; or `check <file>`: a package file on the server is
 *    copied there and checked (manifest, each file's SHA-256 and count). `--wait` runs the job queue here until the
 *    check is done. Then the command prints what the package holds and what stays behind in the cloud
 *    (`manifest.excluded`): nothing is imported yet.
 * 2. `confirm`: the import. `--users=create|unlinked` says whether WordPress accounts are created for the members
 *    no account matches (required when the site does not let visitors register); `--no-switch` keeps the site in
 *    cloud mode at the end (by default the import switches it to local mode).
 * 3. `status` prints the state, the report at the end; `retry` queues a stopped import again; `cancel` forgets it.
 *
 * ## EXAMPLES
 *
 *     $ wp quelora-comments cloud-import fetch --wait
 *     $ wp quelora-comments cloud-import check /tmp/quelora-export-example.zip --wait
 *     $ wp quelora-comments cloud-import confirm --users=create --wait
 *     $ wp quelora-comments cloud-import status
 */
final class CloudImportCommand
{
    /** The command's name under `wp`. */
    public const NAME = 'quelora-comments cloud-import';

    /** How long `--wait` runs the queue before giving up, in seconds. */
    public const WAIT_SECONDS = 3600;

    /** @var Closure(): CloudImport */
    private Closure $import;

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

    /** @var (Closure(): CloudFetch)|null */
    private ?Closure $fetch;

    /** @var Closure(): void */
    private Closure $pause;

    /**
     * @param Closure(): CloudImport $import   The import, built when a subcommand runs.
     * @param Closure(string): void  $log      Prints a line (WP_CLI::log).
     * @param Closure(string): void  $success  Prints the final line (WP_CLI::success).
     * @param Closure(string): void  $error    Prints an error and stops (WP_CLI::error).
     * @param Closure(string): void  $warning  Prints a warning (WP_CLI::warning).
     * @param Closure(): void        $runQueue Runs the job queue once, as WP-Cron does.
     * @param Closure(): int         $clock    Unix time, for `--wait`'s limit.
     * @param (Closure(): CloudFetch)|null $fetch The download of Quelora Cloud's package; null where not built.
     * @param (Closure(): void)|null  $pause    Waits a moment between two runs of the queue; half a second when null.
     */
    public function __construct(
        Closure $import,
        Closure $log,
        Closure $success,
        Closure $error,
        Closure $warning,
        Closure $runQueue,
        Closure $clock,
        ?Closure $fetch = null,
        ?Closure $pause = null
    ) {
        $this->import = $import;
        $this->log = $log;
        $this->success = $success;
        $this->error = $error;
        $this->warning = $warning;
        $this->runQueue = $runQueue;
        $this->clock = $clock;
        $this->fetch = $fetch;
        $this->pause = $pause ?? static function (): void {
            usleep(500_000);
        };
    }

    /**
     * Brings the data back from Quelora Cloud (cloud mode): the cloud makes the site's package, the site downloads it,
     * verifies its SHA-256 and checks it. Nothing is imported until `confirm`.
     *
     * ## OPTIONS
     *
     * [--wait]
     * : Run the job queue here until the package is downloaded and checked.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function fetch(array $args, array $assocArgs): void
    {
        $fetch = $this->fetch;
        if (null === $fetch) {
            ($this->error)('The download from Quelora Cloud is not available.');

            return;
        }
        if (!$this->attempt(fn () => $fetch()->start(0))) {
            return;
        }
        $this->finish(isset($assocArgs['wait']));
    }

    /**
     * Copies a package into the import folder and checks it. Nothing is imported until `confirm`.
     *
     * ## OPTIONS
     *
     * <file>
     * : The package (a ZIP exported from Quelora Cloud).
     *
     * [--wait]
     * : Run the job queue here until the check is done.
     *
     * @param array<int, string>    $args      The file.
     * @param array<string, string> $assocArgs Options.
     */
    public function check(array $args, array $assocArgs): void
    {
        $file = $args[0] ?? '';
        $done = $this->attempt(function () use ($file): void {
            ($this->import)()->copyFrom($file);
            ($this->import)()->check();
        });
        if (!$done) {
            return;
        }
        $this->finish(isset($assocArgs['wait']));
    }

    /**
     * Imports the checked package.
     *
     * ## OPTIONS
     *
     * [--users=<choice>]
     * : Accounts for the members no WordPress account matches.
     * ---
     * options:
     *   - create
     *   - unlinked
     * ---
     *
     * [--no-switch]
     * : Stay in cloud mode once the data is in.
     *
     * [--wait]
     * : Run the job queue here until the import is done.
     *
     * @param array<int, string>          $args      Positional arguments (none).
     * @param array<string, string|bool>  $assocArgs Options.
     */
    public function confirm(array $args, array $assocArgs): void
    {
        $users = isset($assocArgs['users']) ? (string) $assocArgs['users'] : null;
        $switch = false !== ($assocArgs['switch'] ?? true);
        if (!$this->attempt(fn () => ($this->import)()->confirm($users, $switch))) {
            return;
        }
        $this->finish(isset($assocArgs['wait']));
    }

    /**
     * Prints the import: the package, what stays behind in the cloud, the progress, the report.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function status(array $args, array $assocArgs): void
    {
        $this->finish(false);
    }

    /**
     * Queues a stopped check or import again from where it stopped.
     *
     * ## OPTIONS
     *
     * [--wait]
     * : Run the job queue here until it is done.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function retry(array $args, array $assocArgs): void
    {
        $retried = false;
        $done = $this->attempt(function () use (&$retried): void {
            $retried = (null !== $this->fetch && ($this->fetch)()->retry()) || ($this->import)()->retry();
        });
        if (!$done) {
            return;
        }
        if (!$retried) {
            ($this->error)(ImportRefused::because(ImportRefused::NOTHING_TO_RETRY)->getMessage());

            return;
        }
        $this->finish(isset($assocArgs['wait']));
    }

    /**
     * Forgets the import and removes its files (what an import wrote stays).
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function cancel(array $args, array $assocArgs): void
    {
        if ($this->attempt(fn () => ($this->import)()->cancel())) {
            ($this->success)('The import is gone.');
        }
    }

    /**
     * Runs the queue until the import stops moving (with `--wait`), then prints it.
     */
    private function finish(bool $wait): void
    {
        try {
            $import = ($this->import)()->describe();
            if ($wait) {
                $until = ($this->clock)() + self::WAIT_SECONDS;
                while ($this->moving($import) && ($this->clock)() < $until) {
                    ($this->runQueue)();
                    $import = ($this->import)()->describe();
                    if ('fetching' === $import['status']) {
                        // The cloud makes the package between two reads: no need to ask it again at once.
                        ($this->pause)();
                    }
                }
            }
        } catch (DatabaseError) {
            ($this->error)('The import state cannot be read.');

            return;
        }
        $this->print($import);
    }

    /**
     * Whether the import moves on by itself: a download, a check or an import whose jobs are open.
     *
     * @param array<string, mixed> $import CloudImport::describe().
     */
    private function moving(array $import): bool
    {
        if ('fetching' === $import['status']) {
            $fetch = is_array($import['fetch'] ?? null) ? $import['fetch'] : [];

            return null === ($fetch['problem'] ?? null) && true !== ($fetch['stopped'] ?? false);
        }

        return in_array($import['status'], ['checking', 'importing'], true);
    }

    /**
     * @param array<string, mixed> $import CloudImport::describe().
     */
    private function print(array $import): void
    {
        $status = (string) $import['status'];
        if ('idle' === $status) {
            ($this->success)('No import.');

            return;
        }
        $progress = is_array($import['progress'] ?? null)
            ? sprintf(' (%1$d/%2$d steps)', $import['progress']['done'], $import['progress']['total'])
            : '';
        ($this->log)("Import: {$status}{$progress}.");
        $fetch = is_array($import['fetch'] ?? null) ? $import['fetch'] : null;
        if ('fetching' === $status && null !== $fetch) {
            ($this->log)(sprintf(
                'Download from Quelora Cloud: %1$s, %2$d of %3$d bytes.',
                (string) $fetch['phase'],
                (int) $import['received'],
                (int) $import['size']
            ));
            if (is_array($fetch['problem'] ?? null)) {
                ($this->error)(
                    'The download stopped: ' . $fetch['problem']['code']
                    . ('' === $fetch['problem']['message'] ? '' : ' (' . $fetch['problem']['message'] . ')')
                    . '. Run `retry` to go on.'
                );

                return;
            }
            if (true === $fetch['stopped']) {
                ($this->error)('The download stopped: ' . (string) $fetch['error'] . ' Run `retry` to go on.');

                return;
            }
        }
        $package = $import['package'] ?? null;
        if (is_array($package)) {
            ($this->log)(sprintf(
                'Package of %1$s (%2$s), made %3$s.',
                (string) $package['cid'],
                (string) $package['siteUrl'],
                (string) $package['createdAt']
            ));
            $counts = [];
            foreach ((array) $package['collections'] as $name => $count) {
                $counts[] = "{$name} {$count}";
            }
            ($this->log)('Holds: ' . ([] === $counts ? 'nothing' : implode(', ', $counts)) . '.');
            if (true === $package['adoptsCid']) {
                ($this->log)('This site takes the package\'s client id.');
            }
        }
        $excluded = $import['excluded'] ?? null;
        if (is_array($excluded)) {
            $left = [];
            foreach ((array) $excluded['collections'] as $name => $count) {
                $left[] = "{$name} {$count}";
            }
            ($this->log)('Stays behind in Quelora Cloud: ' . ([] === $left ? 'nothing' : implode(', ', $left)) . '.');
            if ([] !== $excluded['fields']) {
                ($this->log)('Fields not imported: ' . implode(', ', $excluded['fields']) . '.');
            }
        }
        foreach ($import['warnings'] ?? [] as $warning) {
            ($this->warning)((string) $warning);
        }
        if ([] !== ($import['notImported'] ?? [])) {
            ($this->warning)('Not imported (unknown to this plugin): ' . implode(', ', $import['notImported']) . '.');
        }
        $this->printReport($import['report'] ?? null);
        if ('refused' === $status) {
            ($this->error)('The package is refused: ' . (string) ($import['problem']['message'] ?? ''));

            return;
        }
        if ('failed' === $status) {
            ($this->error)('The import stopped: ' . (string) $import['error'] . ' Run `retry` to go on.');

            return;
        }
        if ('ready' === $status) {
            $hint = true === ($import['users']['choiceNeeded'] ?? false) ? ' --users=create|unlinked' : '';
            ($this->success)("Checked. Import it with `wp quelora-comments cloud-import confirm{$hint}`.");

            return;
        }
        ($this->success)('Import: ' . $status);
    }

    /**
     * @param mixed $report The import's report.
     */
    private function printReport(mixed $report): void
    {
        if (!is_array($report)) {
            return;
        }
        foreach ((array) ($report['collections'] ?? []) as $name => $stats) {
            ($this->log)(sprintf(
                '  %1$s: %2$d read, %3$d imported, %4$d skipped.',
                (string) $name,
                (int) $stats['read'],
                (int) $stats['imported'],
                (int) $stats['skipped']
            ));
        }
        foreach ((array) ($report['skipped'] ?? []) as $skipped) {
            ($this->log)(sprintf(
                '  Skipped %1$s line %2$d (%3$s): %4$s',
                (string) $skipped['collection'],
                (int) $skipped['line'],
                (string) ($skipped['id'] ?? '?'),
                (string) $skipped['reason']
            ));
        }
        $posts = $report['posts'] ?? null;
        if (is_array($posts)) {
            ($this->log)(sprintf(
                'Posts linked: %1$d; without a WordPress post: %2$d.',
                $posts['linked'],
                $posts['unlinked']
            ));
            foreach ((array) $posts['sample'] as $post) {
                ($this->log)(sprintf('  %1$s %2$s %3$s', $post['id'], $post['title'] ?? '', $post['link'] ?? ''));
            }
        }
        $profiles = $report['profiles'] ?? null;
        if (is_array($profiles)) {
            $outcomes = [];
            foreach ((array) $profiles['outcomes'] as $outcome => $count) {
                $outcomes[] = "{$outcome} {$count}";
            }
            ($this->log)(
                'Profiles: ' . implode(', ', $outcomes) . '; without an account: ' . $profiles['unlinked'] . '.'
            );
            foreach ((array) $profiles['sample'] as $profile) {
                ($this->log)(sprintf('  %1$s %2$s: %3$s', $profile['id'], $profile['name'] ?? '', $profile['outcome']));
            }
        }
        if (isset($report['switched'])) {
            ($this->log)(true === $report['switched'] ? 'Switched to local mode.' : 'The mode is unchanged.');
        }
        if (is_string($report['switchError'] ?? null)) {
            ($this->warning)('The switch to local mode was refused: ' . $report['switchError']);
        }
    }

    /**
     * Runs an action; on a refusal prints why and returns false.
     */
    private function attempt(Closure $action): bool
    {
        try {
            $action();

            return true;
        } catch (ImportRefused $refused) {
            ($this->error)($refused->getMessage() . ' (' . $refused->reason . ')');
        } catch (ExportFailure $failure) {
            ($this->error)($failure->getMessage());
        } catch (DatabaseError | UnknownJobType) {
            ($this->error)('The site\'s data cannot be read or the job cannot be queued.');
        }

        return false;
    }
}
