<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 6: `quelora_comment_translates`, the translations of comments (decision D83, specs/data-model.md §14.6,
 * the commented-out statement of specs/schema.sql): one row per comment and language, so a comment is sent to the
 * translation provider once per language. Nothing to fill: no comment had a translation before.
 *
 * dbDelta() makes it safe to run again: an existing table is compared, not recreated.
 */
final class CreateCommentTranslates implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_comment_translates';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_comment_translates (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  comment_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  language varchar(35) NOT NULL,
  text mediumtext NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY comment_language (comment_id,language),
  KEY comment_position (comment_id,position)
) ENGINE=InnoDB {charset_collate};';

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 6;
    }

    /**
     * @throws DatabaseError When the table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);
    }
}
