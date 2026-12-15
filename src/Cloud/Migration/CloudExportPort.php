<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Cloud\Migration;

use Closure;
use Quelora\Comments\Cloud\Export\CloudExport;

/**
 * The plugin's export (CloudExport) as the migration uses it; built only when a migration action reads it.
 */
final class CloudExportPort implements MigrationExport
{
    /** @var Closure(): CloudExport */
    private Closure $export;

    /**
     * @param Closure(): CloudExport $export The export.
     */
    public function __construct(Closure $export)
    {
        $this->export = $export;
    }

    /**
     * {@inheritDoc}
     */
    public function describe(): array
    {
        return ($this->export)()->describe();
    }

    /**
     * {@inheritDoc}
     */
    public function start(): string
    {
        return ($this->export)()->start(true)->id;
    }

    /**
     * {@inheritDoc}
     */
    public function path(): ?string
    {
        return ($this->export)()->package()['path'] ?? null;
    }
}
