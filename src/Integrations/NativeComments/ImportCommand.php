<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\NativeComments;

use Closure;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * Imports native WordPress comments into Quelora Comments.
 *
 * Approved comments (not pingbacks or trackbacks) on published posts of the enabled post types are imported once:
 * running the import again only imports comments added since. Comments by guests are imported as read-only history
 * under one placeholder profile. Only in local mode: in cloud mode the comments live in Quelora Cloud.
 *
 * ## EXAMPLES
 *
 *     # Import every comment now.
 *     $ wp quelora-comments import run
 *
 *     # Let the background job import them.
 *     $ wp quelora-comments import start
 *
 *     # How far the import is.
 *     $ wp quelora-comments import status
 */
final class ImportCommand
{
    /** The command's name under `wp`. */
    public const NAME = 'quelora-comments import';

    /** @var Closure(string): void */
    private Closure $log;

    /** @var Closure(string): void */
    private Closure $success;

    /** @var Closure(string): void */
    private Closure $error;

    /**
     * @param NativeImport           $import  The import.
     * @param Closure(string): void  $log     Prints a line (WP_CLI::log).
     * @param Closure(string): void  $success Prints the final line (WP_CLI::success).
     * @param Closure(string): void  $error   Prints an error and stops (WP_CLI::error).
     */
    public function __construct(private NativeImport $import, Closure $log, Closure $success, Closure $error)
    {
        $this->log = $log;
        $this->success = $success;
        $this->error = $error;
    }

    /**
     * Imports the native comments now, in this process, batch after batch.
     *
     * ## OPTIONS
     *
     * [--batch=<number>]
     * : Native comments read per batch, from 1 to 500.
     * ---
     * default: 100
     * ---
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options.
     */
    public function run(array $args, array $assocArgs): void
    {
        $size = (string) ($assocArgs['batch'] ?? (string) NativeCommentImporter::BATCH);
        if (1 !== preg_match('/^[1-9]\d{0,2}$/D', $size) || (int) $size > 500) {
            ($this->error)(__('--batch must be a number from 1 to 500.', 'quelora-comments'));

            return;
        }
        try {
            $totals = $this->import->runAll(function (ImportBatch $batch): void {
                ($this->log)(sprintf(
                    /* translators: 1: native comment id, 2: number of comments, 3: number of comments. */
                    __('Read up to comment %1$d: %2$d imported, %3$d skipped.', 'quelora-comments'),
                    $batch->lastId,
                    $batch->imported,
                    $batch->skipped
                ));
            }, (int) $size);
            $progress = $this->import->status()->progress;
        } catch (NativeImportUnavailable) {
            ($this->error)(self::unavailable());

            return;
        } catch (DatabaseError | DuplicateRow $failure) {
            ($this->error)($failure->getMessage());

            return;
        }
        ($this->success)(sprintf(
            /* translators: 1: number of comments, 2: number of comments, 3: the progress line. */
            __('Imported %1$d comments, skipped %2$d without text. %3$s', 'quelora-comments'),
            $totals->imported,
            $totals->skipped,
            self::progressLine($progress)
        ));
    }

    /**
     * Queues the import for the background job queue; WP-Cron runs it in batches.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function start(array $args, array $assocArgs): void
    {
        try {
            $jobId = $this->import->start();
        } catch (NativeImportUnavailable) {
            ($this->error)(self::unavailable());

            return;
        } catch (DatabaseError | UnknownJobType $failure) {
            ($this->error)($failure->getMessage());

            return;
        }
        ($this->success)(
            null === $jobId
                ? __('An import is already queued or running.', 'quelora-comments')
                : __('The import was queued; WP-Cron runs it in the background.', 'quelora-comments')
        );
    }

    /**
     * Shows how far the import is.
     *
     * @param array<int, string>    $args      Positional arguments (none).
     * @param array<string, string> $assocArgs Options (none).
     */
    public function status(array $args, array $assocArgs): void
    {
        try {
            $status = $this->import->status();
        } catch (DatabaseError $failure) {
            ($this->error)($failure->getMessage());

            return;
        }
        ($this->log)(self::progressLine($status->progress));
        /* translators: %s: running, waiting, failed or idle. */
        ($this->log)(sprintf(__('Background import: %s.', 'quelora-comments'), $status->state));
        if (null !== $status->lastError) {
            /* translators: %s: technical error message. */
            ($this->log)(sprintf(__('Last error: %s', 'quelora-comments'), $status->lastError));
        }
        if (!$status->available) {
            ($this->log)(self::unavailable());
        }
    }

    /**
     * Why the import does not run outside local mode.
     */
    private static function unavailable(): string
    {
        return __(
            'The import works in local mode only: in cloud mode the comments live in Quelora Cloud.',
            'quelora-comments'
        ) . ' ' . __('Import them in local mode, before moving to the cloud.', 'quelora-comments');
    }

    /**
     * The progress as one line.
     */
    private static function progressLine(ImportProgress $progress): string
    {
        return sprintf(
            /* translators: 1-4: numbers of comments. */
            __('%1$d of %2$d importable comments imported, %3$d skipped, %4$d remaining.', 'quelora-comments'),
            $progress->imported,
            $progress->importable,
            $progress->skipped,
            $progress->remaining()
        );
    }
}
