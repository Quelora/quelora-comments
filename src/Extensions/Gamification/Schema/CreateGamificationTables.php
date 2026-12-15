<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Schema;

use Closure;
use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Migration;
use wpdb;

/**
 * The gamification extension's migration 1 (specs/gamification.md §3): its nine tables, created when an administrator
 * first turns it on, never by the core schema. The statements follow specs/schema.sql's rules (its commented
 * "extension: gamification" section holds the same DDL): OIDs as ascii `char(24)`, UTC `datetime(3)`, signed
 * `bigint(20)` for XP, coins and prices, ENUMs as ascii `varchar` checked in PHP, JSON as `longtext` without a DB
 * default (PHP always writes it), Mongo field names kept and sub-documents flattened with `_`.
 *
 * Since migration 3 (task 7.10) levels, quests and shop items have a `translations` column (specs/gamification.md
 * §3.13); a site created before gets it from AddTranslations.
 *
 * dbDelta() makes it safe to run again: existing tables are compared, not recreated. Every table is checked
 * afterwards, so a half-created schema fails the migration and the extension stays off.
 */
final class CreateGamificationTables implements Migration
{
    private const ASCII = 'CHARACTER SET ascii COLLATE ascii_bin';

    private const OID = 'char(24) ' . self::ASCII;

    /**
     * The CREATE TABLE statements by base name, with `{prefix}` and `{charset_collate}`.
     *
     * @return array<string, string>
     */
    public static function statements(): array
    {
        $oid = self::OID;
        $ascii = self::ASCII;

        return [
            GamificationTables::PROFILES => "CREATE TABLE {prefix}quelora_gamification_profiles (
  _id $oid NOT NULL,
  profile_id $oid NOT NULL,
  walletBalance bigint(20) NOT NULL DEFAULT 0,
  lifetimePoints bigint(20) NOT NULL DEFAULT 0,
  monthlyPoints bigint(20) NOT NULL DEFAULT 0,
  monthly_period char(7) $ascii NOT NULL,
  currentLevel $oid NULL DEFAULT NULL,
  equippedFrame_assetUrl varchar(255) NULL DEFAULT NULL,
  equippedFrame_shape varchar(8) $ascii NOT NULL DEFAULT 'CIRCULAR',
  streaks_current int(11) NOT NULL DEFAULT 0,
  streaks_longest int(11) NOT NULL DEFAULT 0,
  streaks_lastActionDate char(10) $ascii NULL DEFAULT NULL,
  streaks_lastClaimDate char(10) $ascii NULL DEFAULT NULL,
  streaks_freezeInventory int(11) NOT NULL DEFAULT 0,
  milestones longtext NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_id (profile_id),
  KEY monthly (monthly_period,monthlyPoints),
  KEY lifetime (lifetimePoints)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::LEVELS => "CREATE TABLE {prefix}quelora_gamification_levels (
  _id $oid NOT NULL,
  name varchar(64) NOT NULL,
  description varchar(500) NULL DEFAULT NULL,
  minPoints bigint(20) NOT NULL DEFAULT 0,
  avatarFrameUrl varchar(255) NULL DEFAULT NULL,
  sort_order int(11) NOT NULL DEFAULT 0,
  perks longtext NOT NULL,
  created_at datetime(3) NOT NULL,
  translations longtext NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY minPoints (minPoints)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::RULES => "CREATE TABLE {prefix}quelora_gamification_rules (
  _id $oid NOT NULL,
  actionType varchar(20) $ascii NOT NULL,
  xpReward int(11) NOT NULL DEFAULT 0,
  coinReward int(11) NOT NULL DEFAULT 0,
  reputation double NOT NULL DEFAULT 0,
  qualityCheck_enabled tinyint(1) NOT NULL DEFAULT 0,
  qualityCheck_contentType varchar(7) $ascii NOT NULL DEFAULT 'NONE',
  qualityCheck_minScore double NOT NULL DEFAULT 0.1,
  dailyLimit int(11) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY  (_id),
  UNIQUE KEY actionType (actionType)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::LEDGERS => "CREATE TABLE {prefix}quelora_gamification_ledgers (
  _id $oid NOT NULL,
  profile_id $oid NOT NULL,
  amount bigint(20) NOT NULL DEFAULT 0,
  xpAmount bigint(20) NOT NULL DEFAULT 0,
  type varchar(18) $ascii NOT NULL,
  source varchar(32) $ascii NOT NULL,
  reference_id $oid NULL DEFAULT NULL,
  description varchar(191) NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  event_id $oid NULL DEFAULT NULL,
  subject_key char(64) $ascii NULL DEFAULT NULL,
  reverses_id $oid NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY event_id (event_id),
  UNIQUE KEY reverses_id (reverses_id),
  KEY profile_created (profile_id,created_at),
  KEY type_created (type,created_at),
  KEY created_at (created_at),
  KEY profile_source_created (profile_id,source,created_at),
  KEY subject_key (subject_key)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::QUESTS => "CREATE TABLE {prefix}quelora_gamification_quests (
  _id $oid NOT NULL,
  title varchar(100) NOT NULL,
  description varchar(500) NULL DEFAULT NULL,
  icon varchar(40) $ascii NOT NULL DEFAULT 'star',
  frequency varchar(8) $ascii NOT NULL DEFAULT 'DAILY',
  active tinyint(1) NOT NULL DEFAULT 1,
  startDate datetime(3) NULL DEFAULT NULL,
  endDate datetime(3) NULL DEFAULT NULL,
  criteria_actionType varchar(20) $ascii NOT NULL,
  criteria_targetCount int(11) NOT NULL DEFAULT 1,
  criteria_metadataFilter longtext NULL,
  rewards_xp bigint(20) NOT NULL DEFAULT 0,
  rewards_coins bigint(20) NOT NULL DEFAULT 0,
  rewards_badgeId $oid NULL DEFAULT NULL,
  rewards_reputation double NOT NULL DEFAULT 0,
  rewards_reputationStrategy varchar(15) $ascii NULL DEFAULT NULL,
  rewards_qualityCheck_enabled tinyint(1) NOT NULL DEFAULT 0,
  rewards_qualityCheck_contentType varchar(7) $ascii NOT NULL DEFAULT 'NONE',
  rewards_qualityCheck_minScore double NOT NULL DEFAULT 0.1,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime(3) NOT NULL,
  translations longtext NULL,
  PRIMARY KEY  (_id),
  KEY active_frequency (active,frequency)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::QUEST_PROGRESSES => "CREATE TABLE {prefix}quelora_gamification_quest_progresses (
  _id $oid NOT NULL,
  profile_id $oid NOT NULL,
  quest_id $oid NOT NULL,
  periodId varchar(16) $ascii NOT NULL,
  currentCount int(11) NOT NULL DEFAULT 0,
  targetCount int(11) NOT NULL DEFAULT 1,
  status varchar(11) $ascii NOT NULL DEFAULT 'IN_PROGRESS',
  isClaimed tinyint(1) NOT NULL DEFAULT 0,
  claimedAt datetime(3) NULL DEFAULT NULL,
  updated_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_quest_period (profile_id,quest_id,periodId),
  KEY periodId (periodId)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::SHOP_ITEMS => "CREATE TABLE {prefix}quelora_gamification_shop_items (
  _id $oid NOT NULL,
  name varchar(191) NOT NULL,
  description varchar(1000) NULL DEFAULT NULL,
  icon varchar(16) NULL DEFAULT NULL,
  priceCoins bigint(20) NOT NULL DEFAULT 0,
  type varchar(10) $ascii NOT NULL,
  effectType varchar(19) $ascii NOT NULL,
  metadata longtext NOT NULL,
  category varchar(8) $ascii NOT NULL DEFAULT 'UTILITY',
  active tinyint(1) NOT NULL DEFAULT 1,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_at datetime(3) NOT NULL,
  translations longtext NULL,
  PRIMARY KEY  (_id),
  KEY name (name),
  KEY active_order (active,sort_order)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::INVENTORIES => "CREATE TABLE {prefix}quelora_gamification_inventories (
  _id $oid NOT NULL,
  profile_id $oid NOT NULL,
  item_id $oid NOT NULL,
  quantity int(11) NOT NULL DEFAULT 1,
  isActive tinyint(1) NOT NULL DEFAULT 0,
  metadata longtext NOT NULL,
  expiresAt datetime(3) NULL DEFAULT NULL,
  created_at datetime(3) NOT NULL,
  PRIMARY KEY  (_id),
  UNIQUE KEY profile_item (profile_id,item_id),
  KEY profile_active (profile_id,isActive)
) ENGINE=InnoDB {charset_collate};",
            GamificationTables::EVENTS => "CREATE TABLE {prefix}quelora_gamification_events (
  _id $oid NOT NULL,
  action_type varchar(20) $ascii NOT NULL,
  kind varchar(6) $ascii NOT NULL,
  profile_id $oid NOT NULL,
  subject_key char(64) $ascii NOT NULL,
  reference_id $oid NULL DEFAULT NULL,
  occurred_at datetime(3) NOT NULL,
  processed_at datetime(3) NULL DEFAULT NULL,
  outcome longtext NULL,
  reversed_at datetime(3) NULL DEFAULT NULL,
  PRIMARY KEY  (_id),
  KEY pending (processed_at,occurred_at),
  KEY subject (subject_key,kind,processed_at),
  KEY profile (profile_id)
) ENGINE=InnoDB {charset_collate};",
        ];
    }

    /** @var Closure(list<string>): mixed */
    private Closure $dbDelta;

    /**
     * @param wpdb                                $db      Database access (prefix, charset, error reporting).
     * @param (Closure(list<string>): mixed)|null $dbDelta Test seam; defaults to WordPress's dbDelta().
     */
    public function __construct(private wpdb $db, ?Closure $dbDelta = null)
    {
        $this->dbDelta = $dbDelta ?? static function (array $queries) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';

            return dbDelta($queries);
        };
    }

    public function version(): int
    {
        return 1;
    }

    /**
     * @throws DatabaseError When a statement fails or a table is missing afterwards.
     */
    public function up(): void
    {
        $tables = new GamificationTables($this->db->prefix);
        $replacements = ['{prefix}' => $this->db->prefix, '{charset_collate}' => $this->db->get_charset_collate()];
        $queries = [];
        foreach (self::statements() as $statement) {
            $queries[] = strtr($statement, $replacements);
        }
        $this->db->last_error = '';
        ($this->dbDelta)($queries);
        if ('' !== $this->db->last_error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged.
            throw new DatabaseError(sprintf('Creating the gamification tables failed: %s', $this->db->last_error));
        }
        foreach ($tables->all() as $name) {
            if (!$this->exists($name)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; logged.
                throw new DatabaseError(sprintf('Table %s was not created.', $name));
            }
        }
    }

    /**
     * Whether a table can be read. Unlike SHOW TABLES, this also sees temporary tables (the test suite's).
     */
    private function exists(string $name): bool
    {
        $wpdb = $this->db;
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a schema check, nothing to cache.
        $result = $wpdb->query($wpdb->prepare('SELECT 1 FROM %i LIMIT 0', $name));
        $wpdb->suppress_errors($suppressed);
        $wpdb->last_error = '';

        return false !== $result;
    }
}
