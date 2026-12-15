<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 8: `quelora_rate_events` (decision D88, amending D70), the rate-limit counters of sites without a
 * persistent object cache for the requests that create no row of their own but can cost an outbound call. One row
 * per bucket (a hash of the limiter's name and the member or address) and fixed window, with the number of events
 * counted in it; the primary key is what the upsert of each event relies on, and the `window_start` index serves
 * the hourly prune.
 *
 * Plugin infrastructure, like `quelora_jobs`: local only, never exported, kept for minutes. Nothing to fill.
 * dbDelta() makes it safe to run again: an existing table is compared, not recreated.
 */
final class CreateRateEvents implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_rate_events';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_rate_events (
  bucket char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  window_start int(10) unsigned NOT NULL,
  event_count int(10) unsigned NOT NULL,
  PRIMARY KEY  (bucket,window_start),
  KEY window_start (window_start)
) ENGINE=InnoDB {charset_collate};';

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 8;
    }

    /**
     * @throws DatabaseError When the table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);
    }
}
