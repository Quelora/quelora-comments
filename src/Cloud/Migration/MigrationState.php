<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

/**
 * The record of one move to Quelora Cloud (specs/cloud-mode.md §6.5), kept in the option
 * `quelora_comments_cloud_migration` by MigrationStore. The mode (`quelora_comments_mode`) says where the site is;
 * this says how it got there:
 *
 * - `id`, `startedAt`: the migration, started in local mode (the mode becomes `migrating`).
 * - `exportId`, `baseline`: the export the migration made (CloudExport's run id) and the fingerprint of the
 *   community data taken just before it started (CommunityFingerprint), so the switch knows whether the site changed
 *   since (`export_outdated`).
 * - `upload`: the upload of that package to Quelora Cloud and the cloud's import of it (PackageUploader, UploadRecord).
 * - `handover`: the proof that Quelora Cloud holds that package's data: the cloud's import of it is `done` (its id
 *   and report counts), or, on a development site only, an administrator's confirmation by SHA-256 through WP-CLI
 *   (the cloud operator's loader): the package's file name, size and SHA-256, the user and the time.
 * - `switchedAt`: when the site switched to cloud mode; `returnedAt`: when it switched back to local mode.
 * - `imported`: the last import from Quelora Cloud whose data is in (stage 5.8): its run, when it finished and when
 *   its package was made; one made after the switch brings back what the cloud holds, so the way back needs no
 *   `cloud_data_not_imported` acknowledgement.
 *
 * Times are epoch milliseconds.
 */
final class MigrationState
{
    /**
     * @param string                                                     $id         24 hex.
     * @param int                                                        $startedAt  When the migration started.
     * @param string|null                                                $exportId   The migration's export run.
     * @param array{at: int, value: string}|null                         $baseline   The fingerprint before it.
     * @param array{at: int, by: int, file: string, size: int, sha256: string, importId?: string|null,
     *              report?: array<string, mixed>|null}|null $handover The hand-over.
     * @param int|null                                                   $switchedAt When the site switched to cloud.
     * @param int|null                                                   $returnedAt When it switched back to local.
     * @param array{id: string, at: int, packageCreatedAt: int}|null      $imported   The last import's data in.
     * @param array<string, mixed>|null                                  $upload     The upload (UploadRecord).
     */
    public function __construct(
        public string $id,
        public int $startedAt,
        public ?string $exportId = null,
        public ?array $baseline = null,
        public ?array $handover = null,
        public ?int $switchedAt = null,
        public ?int $returnedAt = null,
        public ?array $imported = null,
        public ?array $upload = null
    ) {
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
            'startedAt' => $this->startedAt,
            'exportId' => $this->exportId,
            'baseline' => $this->baseline,
            'handover' => $this->handover,
            'switchedAt' => $this->switchedAt,
            'returnedAt' => $this->returnedAt,
            'imported' => $this->imported,
            'upload' => $this->upload,
        ];
    }

    /**
     * A state from its stored form; null when the value is not one (a damaged option counts as no migration).
     */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['id'] ?? null) || !is_int($value['startedAt'] ?? null)) {
            return null;
        }
        $baseline = $value['baseline'] ?? null;
        $baseline = is_array($baseline) && is_int($baseline['at'] ?? null) && is_string($baseline['value'] ?? null)
            ? ['at' => $baseline['at'], 'value' => $baseline['value']]
            : null;
        $handover = $value['handover'] ?? null;
        $handover = is_array($handover) && is_int($handover['at'] ?? null) && is_int($handover['by'] ?? null)
            && is_string($handover['file'] ?? null) && is_int($handover['size'] ?? null)
            && is_string($handover['sha256'] ?? null)
            ? [
                'at' => $handover['at'],
                'by' => $handover['by'],
                'file' => $handover['file'],
                'size' => $handover['size'],
                'sha256' => $handover['sha256'],
                'importId' => is_string($handover['importId'] ?? null) ? $handover['importId'] : null,
                'report' => is_array($handover['report'] ?? null) ? $handover['report'] : null,
            ]
            : null;
        $exportId = $value['exportId'] ?? null;
        $switched = $value['switchedAt'] ?? null;
        $returned = $value['returnedAt'] ?? null;
        $imported = $value['imported'] ?? null;
        $imported = is_array($imported) && is_string($imported['id'] ?? null) && is_int($imported['at'] ?? null)
            && is_int($imported['packageCreatedAt'] ?? null)
            ? ['id' => $imported['id'], 'at' => $imported['at'], 'packageCreatedAt' => $imported['packageCreatedAt']]
            : null;

        return new self(
            $value['id'],
            $value['startedAt'],
            is_string($exportId) ? $exportId : null,
            $baseline,
            $handover,
            is_int($switched) ? $switched : null,
            is_int($returned) ? $returned : null,
            $imported,
            UploadRecord::fromArray($value['upload'] ?? null)
        );
    }
}
