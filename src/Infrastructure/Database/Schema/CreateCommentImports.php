<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 7: `quelora_comment_imports`, the map of the import of native WordPress comments (stage 4.8): one row
 * per native comment the importer handled, keyed by its `comment_ID`, with the Quelora comment it became (NULL when
 * it had no text left to import). The primary key is what makes the import idempotent: a comment is mapped once, in
 * the transaction that stores it, so a second run, a retried batch or two runs at once never store it twice.
 *
 * Plugin infrastructure, like `quelora_jobs`: local only, never exported (specs/data-model.md §2). Nothing to fill.
 * dbDelta() makes it safe to run again: an existing table is compared, not recreated.
 */
final class CreateCommentImports implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_comment_imports';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_comment_imports (
  source_id bigint(20) unsigned NOT NULL,
  comment_id char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (source_id),
  KEY comment_id (comment_id)
) ENGINE=InnoDB {charset_collate};';

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 7;
    }

    /**
     * @throws DatabaseError When the table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);
    }
}
