<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Api;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use wpdb;

/**
 * The leaderboard's reads (specs/gamification.md §5.3, decision D119): members ordered by the XP of the current site
 * month or of all time, ties by the gamification row's `_id`. Only members who can be shown are ranked: points in the
 * period, a profile that is neither banned nor erased and belongs to a WordPress account, and whose activity is not
 * private (`settings.privacy.showActivity` is not `onlyme`, Q10).
 *
 * Each read is one statement over the gamification profiles and the core's profiles; the monthly order uses the
 * `monthly` key, the lifetime order the `lifetime` key.
 */
final class Leaderboard extends TableAccess
{
    public const MONTHLY = 'monthly';
    public const LIFETIME = 'lifetime';

    /** The activity setting that hides a member from the leaderboard. */
    private const PRIVATE_ACTIVITY = 'onlyme';

    /**
     * @param TableRegistry $core The core's tables (the members' profiles).
     */
    public function __construct(wpdb $db, GamificationTables $tables, private TableRegistry $core)
    {
        parent::__construct($db, $tables);
    }

    /**
     * The first members of a period.
     *
     * @param string $period self::MONTHLY or self::LIFETIME.
     * @param string $month  The current site month, `YYYY-MM`.
     * @return list<array<string, mixed>> Rows: `gid`, `points`, `lifetimePoints`, `_id`, `author`, `name`, `picture`.
     * @throws DatabaseError
     */
    public function top(string $period, string $month, int $limit): array
    {
        $profiles = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $query = self::LIFETIME === $period
            ? $wpdb->prepare(
                'SELECT g._id AS gid, g.lifetimePoints AS points, g.lifetimePoints, p._id, p.author, p.name, p.picture '
                . 'FROM %i g INNER JOIN %i p ON p._id = g.profile_id WHERE g.lifetimePoints > 0 AND p.isBanned = 0 '
                . 'AND p.isDeleted = 0 AND p.wp_user_id IS NOT NULL AND p.settings_privacy_showActivity <> %s '
                . 'ORDER BY g.lifetimePoints DESC, g._id LIMIT %d',
                $profiles,
                $this->core->name(TableRegistry::PROFILES),
                self::PRIVATE_ACTIVITY,
                $limit
            )
            : $wpdb->prepare(
                'SELECT g._id AS gid, g.monthlyPoints AS points, g.lifetimePoints, p._id, p.author, p.name, p.picture '
                . 'FROM %i g INNER JOIN %i p ON p._id = g.profile_id WHERE g.monthly_period = %s '
                . 'AND g.monthlyPoints > 0 AND p.isBanned = 0 AND p.isDeleted = 0 AND p.wp_user_id IS NOT NULL '
                . 'AND p.settings_privacy_showActivity <> %s ORDER BY g.monthlyPoints DESC, g._id LIMIT %d',
                $profiles,
                $this->core->name(TableRegistry::PROFILES),
                $month,
                self::PRIVATE_ACTIVITY,
                $limit
            );

        return $this->rows($query, $profiles);
    }

    /**
     * The calling member's row when they can be ranked in the period (as top() ranks them): null otherwise.
     *
     * @param string $author The session's `author`.
     * @return array<string, mixed>|null As a row of top().
     * @throws DatabaseError
     */
    public function caller(string $author, string $period, string $month): ?array
    {
        $profiles = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT g._id AS gid, IF(%s = %s, g.lifetimePoints, IF(g.monthly_period = %s, g.monthlyPoints, 0)) '
                . 'AS points, g.lifetimePoints, p._id, p.author, p.name, p.picture FROM %i p INNER JOIN %i g '
                . 'ON g.profile_id = p._id WHERE p.author = %s AND p.isBanned = 0 AND p.isDeleted = 0 '
                . 'AND p.wp_user_id IS NOT NULL AND p.settings_privacy_showActivity <> %s',
                $period,
                self::LIFETIME,
                $month,
                $this->core->name(TableRegistry::PROFILES),
                $profiles,
                $author,
                self::PRIVATE_ACTIVITY
            ),
            $profiles
        );

        return null === $row || (int) $row['points'] <= 0 ? null : $row;
    }

    /**
     * A ranked member's position: 1 + the members ahead (more points, or as many and a lower `_id`).
     *
     * @param array<string, mixed> $member A row of caller().
     * @throws DatabaseError
     */
    public function rankOf(array $member, string $period, string $month): int
    {
        $profiles = $this->table(GamificationTables::PROFILES);
        $wpdb = $this->db;
        $points = (int) $member['points'];
        $query = self::LIFETIME === $period
            ? $wpdb->prepare(
                'SELECT COUNT(*) AS ahead FROM %i g INNER JOIN %i p ON p._id = g.profile_id WHERE '
                . '(g.lifetimePoints > %d OR (g.lifetimePoints = %d AND g._id < %s)) AND p.isBanned = 0 '
                . 'AND p.isDeleted = 0 AND p.wp_user_id IS NOT NULL AND p.settings_privacy_showActivity <> %s',
                $profiles,
                $this->core->name(TableRegistry::PROFILES),
                $points,
                $points,
                (string) $member['gid'],
                self::PRIVATE_ACTIVITY
            )
            : $wpdb->prepare(
                'SELECT COUNT(*) AS ahead FROM %i g INNER JOIN %i p ON p._id = g.profile_id WHERE '
                . 'g.monthly_period = %s AND (g.monthlyPoints > %d OR (g.monthlyPoints = %d AND g._id < %s)) '
                . 'AND p.isBanned = 0 AND p.isDeleted = 0 AND p.wp_user_id IS NOT NULL '
                . 'AND p.settings_privacy_showActivity <> %s',
                $profiles,
                $this->core->name(TableRegistry::PROFILES),
                $month,
                $points,
                $points,
                (string) $member['gid'],
                self::PRIVATE_ACTIVITY
            );
        $row = $this->row($query, $profiles);

        return 1 + (int) ($row['ahead'] ?? 0);
    }
}
