<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

/**
 * The upload of the migration's package to Quelora Cloud and the cloud's import of it (specs/cloud-mode.md §6.5
 * step 4), as MigrationState keeps it (`upload`). An array, stored in the migration's option:
 *
 * - `exportId`, `file`, `size`, `sha256`: the package (the migration's export);
 * - `by`: who started the upload (0 for WP-CLI); `startedAt`, `finishedAt`: epoch milliseconds;
 * - `status`: RUNNING (a job sends the package or follows the cloud's import), DONE (the cloud's import is `done`: the
 *   hand-over), FAILED (the site stopped: a refusal of the cloud, such as `tenant_suspended`, `too_large` or a key it
 *   refused, or the cloud's import `failed`) or REFUSED (the cloud refused the package: its validation);
 * - `phase`: where a RUNNING upload continues: PHASE_OPEN (`POST /imports`), PHASE_SEND (the slices from `received`),
 *   PHASE_COMPLETE (`POST /imports/:id/complete`), PHASE_FOLLOW (`GET /imports/:id` until it is final);
 * - `importId`, `received`: the cloud's import and how many bytes it holds;
 * - `cloud`: the last state of the cloud's import seen (`status`, `progress`, `duplicate`), or null;
 * - `problem`: `{code, message}` when FAILED or REFUSED (the cloud's `problem.code`, or the refusal's code);
 * - `blocking`: another package's upload that holds the tenant (`import_running`: `id`, `status`, `size`,
 *   `received`, `updatedAt`), which only an administrator cancels; null otherwise;
 * - `cancel`: the id of that upload, when the administrator asked to cancel it with this start; null otherwise;
 * - `report`: the cloud's report once DONE (CloudImportReport::of()).
 */
final class UploadRecord
{
    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const REFUSED = 'refused';

    public const PHASE_OPEN = 'open';

    public const PHASE_SEND = 'send';

    public const PHASE_COMPLETE = 'complete';

    public const PHASE_FOLLOW = 'follow';

    /**
     * A new upload of a package, about to open the cloud's import.
     *
     * @return array<string, mixed>
     */
    public static function start(
        string $exportId,
        string $file,
        int $size,
        string $sha256,
        int $by,
        int $now,
        ?string $cancel = null
    ): array {
        return [
            'exportId' => $exportId,
            'file' => $file,
            'size' => $size,
            'sha256' => $sha256,
            'by' => $by,
            'status' => self::RUNNING,
            'phase' => self::PHASE_OPEN,
            'importId' => null,
            'received' => 0,
            'startedAt' => $now,
            'finishedAt' => null,
            'cloud' => null,
            'problem' => null,
            'blocking' => null,
            'cancel' => $cancel,
            'report' => null,
        ];
    }

    /**
     * A record from its stored form; null when the value is not one.
     *
     * @return array<string, mixed>|null
     */
    public static function fromArray(mixed $value): ?array
    {
        if (
            !is_array($value) || !is_string($value['exportId'] ?? null) || !is_string($value['sha256'] ?? null)
            || !is_int($value['size'] ?? null) || !is_int($value['startedAt'] ?? null)
            || !in_array($value['status'] ?? null, [self::RUNNING, self::DONE, self::FAILED, self::REFUSED], true)
        ) {
            return null;
        }
        $phases = [self::PHASE_OPEN, self::PHASE_SEND, self::PHASE_COMPLETE, self::PHASE_FOLLOW];
        $problem = $value['problem'] ?? null;

        return [
            'exportId' => $value['exportId'],
            'file' => is_string($value['file'] ?? null) ? $value['file'] : '',
            'size' => $value['size'],
            'sha256' => $value['sha256'],
            'by' => is_int($value['by'] ?? null) ? $value['by'] : 0,
            'status' => $value['status'],
            'phase' => in_array($value['phase'] ?? null, $phases, true) ? $value['phase'] : self::PHASE_OPEN,
            'importId' => is_string($value['importId'] ?? null) ? $value['importId'] : null,
            'received' => is_int($value['received'] ?? null) ? $value['received'] : 0,
            'startedAt' => $value['startedAt'],
            'finishedAt' => is_int($value['finishedAt'] ?? null) ? $value['finishedAt'] : null,
            'cloud' => is_array($value['cloud'] ?? null) ? $value['cloud'] : null,
            'problem' => is_array($problem) && is_string($problem['code'] ?? null)
                ? ['code' => $problem['code'], 'message' => (string) ($problem['message'] ?? '')]
                : null,
            'blocking' => is_array($value['blocking'] ?? null) ? $value['blocking'] : null,
            'cancel' => is_string($value['cancel'] ?? null) ? $value['cancel'] : null,
            'report' => is_array($value['report'] ?? null) ? $value['report'] : null,
        ];
    }
}
