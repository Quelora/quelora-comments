<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database;

/**
 * One versioned, forward-only change to the plugin's database schema or stored data.
 *
 * Versions are positive integers, unique and increasing; the runner applies every migration whose version is
 * greater than the stored schema version, in order. A migration must be safe to run again after a partial failure
 * (dbDelta() and "IF NOT EXISTS" make that straightforward).
 */
interface Migration
{
    /**
     * The schema version reached once this migration has run.
     */
    public function version(): int;

    /**
     * Applies the change. Throws on failure; the stored version then stays at the previous migration.
     */
    public function up(): void;
}
