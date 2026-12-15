<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Quests;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;
use wpdb;

/**
 * `quelora_gamification_quest_progresses` (specs/gamification.md §3.8, §4.7): one row per member, quest and period,
 * unique on the three. The tick counts and uncounts under the member's profile lock; a claim locks the row after
 * that same profile lock, so counts and claims of one member never interleave (§4.4, §5.4).
 */
final class ProgressStore extends TableAccess
{
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const COMPLETED = 'COMPLETED';

    /**
     * @param ObjectIdGenerator $ids `_id` of new rows.
     */
    public function __construct(wpdb $db, GamificationTables $tables, private ObjectIdGenerator $ids)
    {
        parent::__construct($db, $tables);
    }

    /**
     * Counts one action in a period: creates the row at 1 or adds 1, and copies the quest's current target (G12).
     * Counting goes on past the target and after a claim, as in the cloud; the status changes only with a claim.
     *
     * @param string $now `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function count(string $profileId, Quest $quest, string $periodId, string $now): void
    {
        $table = $this->table(GamificationTables::QUEST_PROGRESSES);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'INSERT INTO %i (_id, profile_id, quest_id, periodId, currentCount, targetCount, status, isClaimed, '
                . 'updated_at) VALUES (%s, %s, %s, %s, 1, %d, %s, 0, %s) ON DUPLICATE KEY UPDATE '
                . 'currentCount = currentCount + 1, targetCount = %d, updated_at = %s',
                $table,
                $this->ids->generate(),
                $profileId,
                $quest->id,
                $periodId,
                $quest->target,
                self::IN_PROGRESS,
                $now,
                $quest->target,
                $now
            ),
            $table,
            'insert into'
        );
    }

    /**
     * Takes back one counted action from an unclaimed period (a revoke, §4.3). The count stops at 0, except for an
     * INFINITE quest (`$debt`): there a claim already used the action, so the count goes below 0 and the next
     * action pays it back instead of counting towards another completion.
     *
     * @param bool   $debt Whether the count may go below 0.
     * @param string $now  `datetime(3)` UTC.
     * @return bool Whether a row changed.
     * @throws DatabaseError
     */
    public function uncount(string $profileId, string $questId, string $periodId, bool $debt, string $now): bool
    {
        $table = $this->table(GamificationTables::QUEST_PROGRESSES);
        $wpdb = $this->db;

        return 1 === $this->write(
            $wpdb->prepare(
                'UPDATE %i SET currentCount = IF(%d = 1, currentCount - 1, GREATEST(currentCount - 1, 0)), '
                . 'updated_at = %s WHERE profile_id = %s AND quest_id = %s AND periodId = %s AND isClaimed = 0',
                $table,
                $debt ? 1 : 0,
                $now,
                $profileId,
                $questId,
                $periodId
            ),
            $table,
            'update'
        );
    }

    /**
     * The member's row of a quest's period, locked until the transaction ends; null when there is none.
     *
     * @throws DatabaseError
     */
    public function lock(string $profileId, string $questId, string $periodId): ?Progress
    {
        $table = $this->table(GamificationTables::QUEST_PROGRESSES);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE profile_id = %s AND quest_id = %s AND periodId = %s FOR UPDATE',
                $table,
                $profileId,
                $questId,
                $periodId
            ),
            $table
        );

        return null === $row ? null : Progress::fromRow($row);
    }

    /**
     * Records a claim of a locked row: the period closed (`isClaimed`, `COMPLETED`); for an INFINITE quest the
     * target taken off the count instead, so it can be completed again (§4.7).
     *
     * @param string $now `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function claim(Progress $progress, Quest $quest, string $now): void
    {
        $table = $this->table(GamificationTables::QUEST_PROGRESSES);
        $wpdb = $this->db;
        $query = $quest->repeats()
            ? $wpdb->prepare(
                'UPDATE %i SET currentCount = currentCount - %d, targetCount = %d, claimedAt = %s, updated_at = %s '
                . 'WHERE _id = %s',
                $table,
                $quest->target,
                $quest->target,
                $now,
                $now,
                $progress->id
            )
            : $wpdb->prepare(
                'UPDATE %i SET isClaimed = 1, status = %s, targetCount = %d, claimedAt = %s, updated_at = %s '
                . 'WHERE _id = %s',
                $table,
                self::COMPLETED,
                $quest->target,
                $now,
                $now,
                $progress->id
            );
        $this->write($query, $table, 'update');
    }

    /**
     * The member's rows of the given periods (the current day, week and LIFETIME), for the member's state.
     *
     * @param list<string> $periods Period ids.
     * @return list<Progress>
     * @throws DatabaseError
     */
    public function inPeriods(string $profileId, array $periods): array
    {
        if ([] === $periods) {
            return [];
        }
        $table = $this->table(GamificationTables::QUEST_PROGRESSES);
        $wpdb = $this->db;

        return array_map(
            static fn (array $row): Progress => Progress::fromRow($row),
            $this->rows(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per period.
                $wpdb->prepare(
                    'SELECT _id, quest_id, periodId, currentCount, isClaimed FROM %i WHERE profile_id = %s '
                    . 'AND periodId IN (' . implode(', ', array_fill(0, count($periods), '%s')) . ') LIMIT %d',
                    $table,
                    $profileId,
                    ...[...$periods, QuestStore::LIMIT * count($periods)]
                ),
                $table
            )
        );
    }
}
