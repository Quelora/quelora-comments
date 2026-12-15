<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;

/**
 * Migration 9: `quelora_profile_followers` and `quelora_profile_follow_requests` (decision D89), the follow
 * relations between members and the requests a member with `followerApproval` on still has to answer
 * (specs/data-model.md §14).
 *
 * A follower row means "follower_id follows profile_id"; the unique key keeps one row per pair, and the
 * `follower_profile` index serves the "whom do I follow" side. A request row means "profile_id asked to follow
 * target_id"; answered requests stay, with their status and `responded_at`. Both start empty: version 1 never
 * stored follows. dbDelta() makes it safe to run again: existing tables are compared, not recreated.
 */
final class CreateFollowerTables implements Migration
{
    /** The followers table's base name. */
    public const FOLLOWERS = 'quelora_profile_followers';

    /** The follow requests table's base name. */
    public const REQUESTS = 'quelora_profile_follow_requests';

    /** The followers table's CREATE TABLE statement, as CurrentSchema lists it. */
    public const FOLLOWERS_STATEMENT = 'CREATE TABLE {prefix}quelora_profile_followers (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  follower_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_follower (profile_id,follower_id),
  KEY profile_id (profile_id),
  KEY follower_profile (follower_id,profile_id)
) ENGINE=InnoDB {charset_collate};';

    /** The follow requests table's CREATE TABLE statement, as CurrentSchema lists it. */
    public const REQUESTS_STATEMENT = "CREATE TABLE {prefix}quelora_profile_follow_requests (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  status varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  created_at datetime(3) NOT NULL,
  responded_at datetime(3) NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  KEY profile_target_status (profile_id,target_id,status),
  KEY target_status (target_id,status)
) ENGINE=InnoDB {charset_collate};";

    public function __construct(private SchemaInstaller $installer)
    {
    }

    public function version(): int
    {
        return 9;
    }

    /**
     * @throws DatabaseError When a table cannot be created.
     */
    public function up(): void
    {
        $this->installer->install([
            self::FOLLOWERS => self::FOLLOWERS_STATEMENT,
            self::REQUESTS => self::REQUESTS_STATEMENT,
        ]);
    }
}
