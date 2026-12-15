<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 1: the version 1 tables of specs/schema.sql and the job queue table.
 *
 * dbDelta() makes it safe to run again: existing tables are compared, not recreated.
 */
final class CreateTablesV1 implements Migration
{
    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 1;
    }

    public function up(): void
    {
        $this->installer->install(TablesV1::statements());
    }
}
