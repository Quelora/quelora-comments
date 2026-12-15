<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Cli;

use Closure;
use Quelora\Comments\Extensions\Gamification\Gamification;
use Quelora\Comments\Extensions\Gamification\Packs\PackImport;
use Quelora\Comments\Extensions\Gamification\Packs\PackImportJob;
use Quelora\Comments\Extensions\Gamification\Packs\PackRefused;
use Quelora\Comments\Extensions\Gamification\Packs\PackRun;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use WP_CLI;

/**
 * Gamification from the command line (specs/gamification.md §6.13): `wp quelora-comments gamification import
 * <file|url>` imports a pack in the foreground, with the same checks and steps as the admin screen's import
 * (PackImport, PackImportJob), and prints the summary. Registered while gamification is on and the site local.
 *
 * ## EXAMPLES
 *
 *     $ wp quelora-comments gamification import /tmp/avatar-frames.gpack
 *     $ wp quelora-comments gamification import https://example.com/packs/avatar-frames.gpack
 */
final class GamificationCommand
{
    /** The command's name under `wp`. */
    public const NAME = 'quelora-comments gamification';

    /** @var Closure(): PackImport */
    private Closure $import;

    /** @var Closure(): PackImportJob */
    private Closure $job;

    /** @var Closure(string): void */
    private Closure $log;

    /** @var Closure(string): void */
    private Closure $success;

    /** @var Closure(string): void */
    private Closure $error;

    /**
     * @param Closure(): PackImport    $import  The import's requests.
     * @param Closure(): PackImportJob $job     Its steps.
     * @param Closure(string): void    $log     Prints a line (WP_CLI::log).
     * @param Closure(string): void    $success Prints the final line (WP_CLI::success).
     * @param Closure(string): void    $error   Prints an error and stops (WP_CLI::error).
     */
    public function __construct(Closure $import, Closure $job, Closure $log, Closure $success, Closure $error)
    {
        $this->import = $import;
        $this->job = $job;
        $this->log = $log;
        $this->success = $success;
        $this->error = $error;
    }

    /**
     * The command over WP-CLI's output.
     */
    public static function forCli(Gamification $services): self
    {
        return new self(
            static fn (): PackImport => $services->packImport(),
            static fn (): PackImportJob => $services->packImportJob(),
            static function (string $message): void {
                WP_CLI::log($message);
            },
            static function (string $message): void {
                WP_CLI::success($message);
            },
            static function (string $message): void {
                WP_CLI::error($message);
            }
        );
    }

    /**
     * Imports a gamification pack (.gpack): items are added or updated by name, frame images stored in the uploads.
     *
     * ## OPTIONS
     *
     * <source>
     * : A .gpack file on this server, or an https:// address to download it from.
     *
     * [--yes]
     * : Overwrite the shop items that have the name of an item of the pack. Without it, such a pack is listed and
     * not imported.
     *
     * @param array<int, string>    $args      The source.
     * @param array<string, string> $assocArgs Options: `yes`.
     */
    public function import(array $args, array $assocArgs): void
    {
        $source = trim($args[0] ?? '');
        try {
            $import = ($this->import)();
            $run = 1 === preg_match('#^[a-z][a-z0-9+.-]*://#i', $source)
                ? $import->fromUrlHere($source)
                : $import->fromFile($source);
            ($this->log)(sprintf('Importing %s…', $run->file));
            $last = '';
            $progress = function (PackRun $run) use (&$last): void {
                $line = sprintf('%s: %d / %d items', $run->step, $run->progress['done'], $run->progress['total']);
                if ($line !== $last) {
                    ($this->log)($line);
                    $last = $line;
                }
            };
            $run = ($this->job)()->runHere($run, $progress);
            if (PackRun::REVIEW === $run->status) {
                foreach ($run->overwrites as $overwrite) {
                    ($this->log)(sprintf('Overwrites: %s', $overwrite['name']));
                }
                if (!isset($assocArgs['yes'])) {
                    $import->cancel();
                    ($this->error)(sprintf(
                        'The pack overwrites %d shop items of the same name. Run the command again with --yes to'
                        . ' overwrite them.',
                        $run->overwriteCount
                    ));

                    return;
                }
                $run = ($this->job)()->runHere($import->confirm(true), $progress);
            }
        } catch (PackRefused $refused) {
            ($this->error)($refused->getMessage());

            return;
        } catch (DatabaseError $failure) {
            ($this->error)('The import could not be saved: ' . $failure->getMessage());

            return;
        }
        $this->report($run);
    }

    /**
     * Prints the outcome.
     */
    private function report(PackRun $run): void
    {
        foreach ($run->errors as $error) {
            $name = '' === $error['name'] ? '(no name)' : $error['name'];
            ($this->log)(sprintf('Failed: %s — %s', $name, $error['error']));
        }
        foreach ($run->warnings as $warning) {
            $name = '' === $warning['name'] ? '(pack)' : $warning['name'];
            ($this->log)(sprintf('Warning: %s — %s', $name, $warning['warning']));
        }
        if (PackRun::FAILED === $run->status) {
            ($this->error)((string) ($run->message ?? 'The import failed.'));

            return;
        }
        ($this->success)(sprintf(
            'Pack imported: %d items, %d added, %d updated, %d failed; %d images stored, %d reused, %d removed.',
            $run->summary['total'],
            $run->summary['inserted'],
            $run->summary['updated'],
            $run->summary['failed'],
            $run->images['stored'],
            $run->images['reused'],
            $run->images['removed']
        ));
    }
}
