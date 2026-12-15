<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Quelora\Comments\Cloud\Export\ExportFailure;
use Quelora\Comments\Cloud\Export\ExportRefused;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;

/**
 * What the migration needs of the export (stage 5.6): its description, a start of its own and the finished package's
 * file. CloudExportPort is the plugin's; the tests of the state machine use a double.
 */
interface MigrationExport
{
    /**
     * The export as CloudExport::describe() shows it: `status` (`idle`, `running`, `failed`, `done`), `id`,
     * `progress`, `package` (`file`, `size`, `sha256`, `createdAt`, `expiresAt`) when done.
     *
     * @return array<string, mixed>
     * @throws DatabaseError
     */
    public function describe(): array;

    /**
     * Starts an export for the migration; returns its run id.
     *
     * @throws ExportRefused  While an export runs.
     * @throws ExportFailure  When the storage folder cannot be created.
     * @throws DatabaseError
     * @throws UnknownJobType
     */
    public function start(): string;

    /**
     * The finished package's absolute path on the server (WP-CLI only, for the cloud operator's loader); null when
     * none is ready.
     */
    public function path(): ?string;
}
