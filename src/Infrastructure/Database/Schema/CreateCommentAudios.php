<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 13: `quelora_comment_audios`, the recordings of audio comments (task 11.3, decision D144; plan
 * specs/audio-comments.md §7). One row per comment: the base64 the widget sent (`audioData`, no `data:` prefix), the
 * seal it was checked against (`audioHash`) and the decoded size (`bytes`, local only).
 *
 * A table rather than files in uploads: a recording leaves the site only through the audio routes and their checks,
 * whatever the web server, and it is written and removed in the comment's own transaction. Nothing to fill: no
 * comment had a recording before.
 *
 * dbDelta() makes it safe to run again: an existing table is compared, not recreated.
 */
final class CreateCommentAudios implements Migration
{
    /** The table's base name. */
    public const TABLE = 'quelora_comment_audios';

    /** The CREATE TABLE statement, as CurrentSchema lists it. */
    public const STATEMENT = 'CREATE TABLE {prefix}quelora_comment_audios (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  comment_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  audioData mediumtext CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  audioHash char(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  bytes int(10) unsigned NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY comment_id (comment_id)
) ENGINE=InnoDB {charset_collate};';

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 13;
    }

    /**
     * @throws DatabaseError When the table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([self::TABLE => self::STATEMENT]);
    }
}
