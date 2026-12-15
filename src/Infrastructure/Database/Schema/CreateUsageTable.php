<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 10: `quelora_usage` (stage 10, decision D142), what the plugin costs the site, by hour. One row per hour
 * (the Unix time of its start) and metric (`rest.threads.read`, `spend.translation`, `jobs.backlog`, …), with
 * counters every metric reads its own way (specs/usage-capacity.md §3): estimated events, measured samples, their
 * summed time in microseconds and summed queries, summed units and the peak. The primary key is what the upsert of a
 * request's buffer relies on, and its first column serves the 90-day read and the purge.
 *
 * Plugin infrastructure, like `quelora_rate_events`: local only, never exported, no IP address or member id in it,
 * kept 90 days. Nothing to fill. dbDelta() makes it safe to run again: an existing table is compared, not recreated.
 */
final class CreateUsageTable implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_usage';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_usage (
  hour_start int(10) unsigned NOT NULL,
  metric varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  events bigint(20) unsigned NOT NULL DEFAULT 0,
  samples int(10) unsigned NOT NULL DEFAULT 0,
  time_us bigint(20) unsigned NOT NULL DEFAULT 0,
  queries bigint(20) unsigned NOT NULL DEFAULT 0,
  units bigint(20) unsigned NOT NULL DEFAULT 0,
  peak bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (hour_start,metric)
) ENGINE=InnoDB {charset_collate};';

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 10;
    }

    /**
     * @throws DatabaseError When the table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);
    }
}
