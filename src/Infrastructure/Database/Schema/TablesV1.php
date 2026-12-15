<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Database\Schema;

/**
 * The version 1 tables: the v1 statements of the design schema (specs/schema.sql), plus the job queue table
 * (docs/architecture.md, "Background jobs").
 *
 * The statements are written for dbDelta(): one field per line, lowercase types, two spaces after PRIMARY KEY, every
 * index named. `{prefix}` and `{charset_collate}` are replaced by SchemaInstaller. Keep this file and
 * specs/schema.sql identical; a DDL fix goes into both.
 */
final class TablesV1
{
    /**
     * CREATE TABLE statements keyed by base table name, in creation order.
     *
     * @return array<string, string>
     */
    public static function statements(): array
    {
        return [
            'quelora_posts' => "CREATE TABLE {prefix}quelora_posts (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  entity char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference text NULL,
  title text NULL,
  link text NULL,
  type varchar(100) NULL,
  description mediumtext NULL,
  image text NULL,
  config longtext NOT NULL,
  sharesCount int(11) NOT NULL DEFAULT 0,
  commentCount int(11) NOT NULL DEFAULT 0,
  likesCount int(11) NOT NULL DEFAULT 0,
  viewsCount int(11) NOT NULL DEFAULT 0,
  moreCommentsRef longtext NULL,
  metadata longtext NULL,
  deletion_status varchar(6) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active',
  deletion_movedToTrashAt datetime(3) NULL DEFAULT NULL,
  deletion_scheduledPurgeAt datetime(3) NULL DEFAULT NULL,
  deletion_movedBy char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  deletion_movedBy_wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  wp_post_id bigint(20) unsigned NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY entity (entity),
  UNIQUE KEY wp_post_id (wp_post_id),
  KEY deletion_status (deletion_status),
  KEY deletion_scheduledPurgeAt (deletion_scheduledPurgeAt),
  FULLTEXT KEY title_description_type (title,description,type)
) ENGINE=InnoDB {charset_collate};",
            'quelora_profiles' => "CREATE TABLE {prefix}quelora_profiles (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  author varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  name varchar(15) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  given_name varchar(255) NULL,
  family_name varchar(255) NULL,
  email varchar(254) NULL,
  picture mediumtext NULL,
  background mediumtext NULL,
  locale varchar(35) NULL,
  bookmarksCount int(11) NOT NULL DEFAULT 0,
  commentsCount int(11) NOT NULL DEFAULT 0,
  followersCount int(11) NOT NULL DEFAULT 0,
  followingCount int(11) NOT NULL DEFAULT 0,
  blockedCount int(11) NOT NULL DEFAULT 0,
  likesCount int(11) NOT NULL DEFAULT 0,
  sharesCount int(11) NOT NULL DEFAULT 0,
  isBanned tinyint(1) NOT NULL DEFAULT 0,
  isDeleted tinyint(1) NOT NULL DEFAULT 0,
  isVerified tinyint(1) NOT NULL DEFAULT 0,
  lastActivityDate datetime(3) NOT NULL,
  trust_score double NOT NULL DEFAULT 0,
  trust_level tinyint(3) unsigned NOT NULL DEFAULT 1,
  trust_last_calc datetime(3) NOT NULL,
  settings_notifications_web tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_email tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_push tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_newFollowers tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_postLikes tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_comments tinyint(1) NOT NULL DEFAULT 1,
  settings_notifications_newPost tinyint(1) NOT NULL DEFAULT 1,
  settings_privacy_followerApproval tinyint(1) NOT NULL DEFAULT 1,
  settings_privacy_showActivity varchar(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'everyone',
  settings_interface_defaultLanguage varchar(35) NOT NULL DEFAULT 'es',
  settings_interface_defaultTheme varchar(6) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'system',
  settings_session_rememberSession tinyint(1) NOT NULL DEFAULT 1,
  lastActivityViewed datetime(3) NOT NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  wp_user_id bigint(20) unsigned NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY author (author),
  UNIQUE KEY name (name),
  UNIQUE KEY wp_user_id (wp_user_id),
  KEY email (email(191)),
  KEY lastActivityDate (lastActivityDate),
  KEY trust_score (trust_score),
  KEY followersCount (followersCount),
  FULLTEXT KEY given_family (given_name,family_name)
) ENGINE=InnoDB {charset_collate};",
            'quelora_comments' => "CREATE TABLE {prefix}quelora_comments (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  post char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  entity char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  parent char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  root char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  author varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  text mediumtext NOT NULL,
  reference text NULL,
  language varchar(35) NOT NULL DEFAULT 'es',
  repliesCount int(11) NOT NULL DEFAULT 0,
  likesCount int(11) NOT NULL DEFAULT 0,
  visible tinyint(1) NOT NULL DEFAULT 1,
  trust_snapshot_level tinyint(3) unsigned NOT NULL DEFAULT 1,
  trust_snapshot_initial_score double NOT NULL DEFAULT 0,
  hasAudio tinyint(1) NOT NULL DEFAULT 0,
  ranking_score double NOT NULL DEFAULT 0,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  KEY post_parent (post,parent),
  KEY post_parent_ranking (post,parent,ranking_score),
  KEY post_parent_likes (post,parent,likesCount),
  KEY parent_ranking (parent,ranking_score),
  KEY root (root),
  KEY profile_created (profile_id,created_at),
  KEY author (author),
  KEY created_at (created_at),
  KEY reference (reference(191)),
  FULLTEXT KEY text (text)
) ENGINE=InnoDB {charset_collate};",
            'quelora_profile_likes' => 'CREATE TABLE {prefix}quelora_profile_likes (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  fk_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  fk_type varchar(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_target (profile_id,fk_type,fk_id),
  KEY target_created (fk_id,fk_type,created_at),
  KEY profile_created (profile_id,created_at),
  KEY profile_id (profile_id)
) ENGINE=InnoDB {charset_collate};',
            'quelora_profile_bookmarks' => 'CREATE TABLE {prefix}quelora_profile_bookmarks (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  post_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_post (profile_id,post_id),
  KEY profile_created (profile_id,created_at)
) ENGINE=InnoDB {charset_collate};',
            'quelora_profile_shares' => 'CREATE TABLE {prefix}quelora_profile_shares (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  post_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  KEY profile_post (profile_id,post_id),
  KEY profile_created (profile_id,created_at),
  KEY post_created (post_id,created_at)
) ENGINE=InnoDB {charset_collate};',
            'quelora_profile_blocks' => "CREATE TABLE {prefix}quelora_profile_blocks (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  blocker_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  blocked_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  blocked_author varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at datetime(3) NOT NULL,
  reason varchar(13) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'other',
  PRIMARY KEY  (_id),
  UNIQUE KEY blocker_blocked (blocker_id,blocked_id),
  KEY blocked_id (blocked_id)
) ENGINE=InnoDB {charset_collate};",
            'quelora_reports' => "CREATE TABLE {prefix}quelora_reports (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_type varchar(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reported_profile char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  context_id char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  status varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  resolution_reason varchar(300) NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY target (target_id,target_type),
  KEY reported_profile (reported_profile),
  KEY status_created (status,created_at)
) ENGINE=InnoDB {charset_collate};",
            'quelora_report_entries' => 'CREATE TABLE {prefix}quelora_report_entries (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  report_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  position int(10) unsigned NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  report_type varchar(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason varchar(500) NULL DEFAULT NULL,
  source varchar(255) NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY report_reporter (report_id,profile_id),
  UNIQUE KEY report_position (report_id,position),
  KEY profile_id (profile_id)
) ENGINE=InnoDB {charset_collate};',
            'quelora_activities' => 'CREATE TABLE {prefix}quelora_activities (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  author varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  target_profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  profile_id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  author_username varchar(191) NOT NULL,
  picture mediumtext NULL,
  action_type varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_type varchar(7) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  target_id char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  target_preview varchar(100) NULL DEFAULT NULL,
  target_author varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  references_profileId char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  references_replyId char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  references_commentId char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  references_entity char(24) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  KEY target_action_created (target_profile_id,action_type,created_at),
  KEY target_action_actor_created (target_profile_id,action_type,profile_id,created_at),
  KEY target_created (target_profile_id,created_at),
  KEY author (author),
  KEY created_at (created_at)
) ENGINE=InnoDB {charset_collate};',
            'quelora_jobs' => "CREATE TABLE {prefix}quelora_jobs (
  _id char(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  type varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload longtext NOT NULL,
  status varchar(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  max_attempts smallint(5) unsigned NOT NULL DEFAULT 5,
  run_after datetime(3) NOT NULL,
  locked_until datetime(3) NULL DEFAULT NULL,
  last_error text NULL,
  created_at datetime(3) NOT NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  KEY status_run_after (status,run_after),
  KEY type_status (type,status)
) ENGINE=InnoDB {charset_collate};",
        ];
    }
}
