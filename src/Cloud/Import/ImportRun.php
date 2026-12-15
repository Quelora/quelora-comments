<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Import;

/**
 * The state of one import from Quelora Cloud (stage 5.8, specs/migration-format.md "Import"), kept between its
 * requests and jobs in the option `quelora_comments_import` (ImportRunStore).
 *
 * Status, in order:
 * - `uploading`: the package arrives in slices (or WP-CLI copies it); `received` of `size` bytes so far.
 * - `checking`: the manifest passed; one `cloud-import` job per file extracts it and checks its SHA-256 and count.
 * - `ready`: everything checks; the administrator reads what stays behind (`manifest.excluded`, the warnings) and
 *   confirms. Nothing was written to the community tables before this point.
 * - `importing`: confirmed; one job per step (ImportSteps): the settings, each collection's batches in dependency
 *   order, the posts' and the profiles' links to WordPress, the counters, the switch to local mode.
 * - `done`: the report is final. `refused`: the package was refused (`problem`), nothing imported.
 * A job out of attempts leaves `checking` or `importing` with no job queued: the import shows as failed until a retry.
 */
final class ImportRun
{
    public const UPLOADING = 'uploading';

    public const CHECKING = 'checking';

    public const READY = 'ready';

    public const IMPORTING = 'importing';

    public const DONE = 'done';

    public const REFUSED = 'refused';

    /** The package is being made by Quelora Cloud and downloaded from it (CloudFetch); `fetch` says where. */
    public const FETCHING = 'fetching';

    /** Users for the profiles that match no account: created, or the profiles left without one (step 5.3). */
    public const USERS_CREATE = 'create';

    public const USERS_UNLINKED = 'unlinked';

    /**
     * @param string                $id         The run's id (24 hex).
     * @param string                $status     See above.
     * @param int                   $startedAt  Epoch milliseconds.
     * @param string                $directory  The run's folder in the import storage.
     * @param string                $file       The uploaded file's name, as given (shown, never a path).
     * @param int                   $size       The package's size in bytes.
     * @param int                   $received   Bytes received so far.
     * @param PackageManifest|null  $manifest   The manifest, once checked.
     * @param string                $step       The next step (ImportSteps).
     * @param int                   $index      The file (checking) or collection (importing) of the step.
     * @param string                $phase      A sub-step (`clear` or `load` of a collection, a counter pass).
     * @param string                $cursor     Where the step continues: a byte offset, a post id or an `_id`.
     * @param array{users: string, switch: bool}|null $options The administrator's choices at the confirmation.
     * @param int|null              $confirmedAt Epoch milliseconds.
     * @param int|null              $importedAt  When the data was in (before the switch), epoch milliseconds.
     * @param int|null              $finishedAt  Epoch milliseconds.
     * @param array{code: string, message: string}|null $problem Why the package was refused.
     * @param array<string, mixed>  $report     The import report (ImportReport).
     * @param int                   $stepsDone  Steps done, for the progress.
     * @param array<string, mixed>  $extensionState Where the current extension's import continues (its own state,
     *                                              PackageImporter::importStep()).
     * @param array<string, mixed>|null $fetch  The download from Quelora Cloud (CloudFetch): `phase` (`export`,
     *                                          `download`), the cloud's `exportId`, the package's `sha256`, `by`,
     *                                          and `problem` `{code, message}` when it stopped; null for an upload.
     */
    public function __construct(
        public string $id,
        public string $status,
        public int $startedAt,
        public string $directory,
        public string $file,
        public int $size,
        public int $received = 0,
        public ?PackageManifest $manifest = null,
        public string $step = '',
        public int $index = 0,
        public string $phase = '',
        public string $cursor = '',
        public ?array $options = null,
        public ?int $confirmedAt = null,
        public ?int $importedAt = null,
        public ?int $finishedAt = null,
        public ?array $problem = null,
        public array $report = [],
        public int $stepsDone = 0,
        public array $extensionState = [],
        public ?array $fetch = null
    ) {
    }

    /**
     * Whether jobs of this run do work now (checking or importing).
     */
    public function working(): bool
    {
        return self::CHECKING === $this->status || self::IMPORTING === $this->status;
    }

    /**
     * The stored form.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'startedAt' => $this->startedAt,
            'directory' => $this->directory,
            'file' => $this->file,
            'size' => $this->size,
            'received' => $this->received,
            'manifest' => $this->manifest?->toArray(),
            'step' => $this->step,
            'index' => $this->index,
            'phase' => $this->phase,
            'cursor' => $this->cursor,
            'options' => $this->options,
            'confirmedAt' => $this->confirmedAt,
            'importedAt' => $this->importedAt,
            'finishedAt' => $this->finishedAt,
            'problem' => $this->problem,
            'report' => $this->report,
            'stepsDone' => $this->stepsDone,
            'extensionState' => $this->extensionState,
            'fetch' => $this->fetch,
        ];
    }

    /**
     * A run from its stored form, or null.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (
            !is_array($value) || !is_string($value['id'] ?? null) || !is_string($value['status'] ?? null)
            || !is_int($value['startedAt'] ?? null) || !is_string($value['directory'] ?? null)
        ) {
            return null;
        }
        $int = static fn (string $key): ?int => is_int($value[$key] ?? null) ? $value[$key] : null;
        /** @var array{users: string, switch: bool}|null $options */
        $options = is_array($value['options'] ?? null) ? $value['options'] : null;
        /** @var array{code: string, message: string}|null $problem */
        $problem = is_array($value['problem'] ?? null) ? $value['problem'] : null;
        /** @var array<string, mixed> $report */
        $report = is_array($value['report'] ?? null) ? $value['report'] : [];
        /** @var array<string, mixed> $extensionState */
        $extensionState = is_array($value['extensionState'] ?? null) ? $value['extensionState'] : [];

        return new self(
            $value['id'],
            $value['status'],
            $value['startedAt'],
            $value['directory'],
            (string) ($value['file'] ?? ''),
            (int) ($value['size'] ?? 0),
            (int) ($value['received'] ?? 0),
            PackageManifest::fromArray($value['manifest'] ?? null),
            (string) ($value['step'] ?? ''),
            (int) ($value['index'] ?? 0),
            (string) ($value['phase'] ?? ''),
            (string) ($value['cursor'] ?? ''),
            $options,
            $int('confirmedAt'),
            $int('importedAt'),
            $int('finishedAt'),
            $problem,
            $report,
            (int) ($value['stepsDone'] ?? 0),
            $extensionState,
            is_array($value['fetch'] ?? null) ? $value['fetch'] : null
        );
    }
}
