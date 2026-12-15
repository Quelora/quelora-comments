<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * `quelora_gamification_ledgers` (specs/gamification.md §3.6): the rows that explain every total. The engine inserts
 * them in the transaction that changes the totals; daily caps are counted here (§4.5), which is what keeps them
 * daily (the cloud's counter never reset, G2).
 */
final class Ledger extends TableAccess
{
    /**
     * Inserts a row. A second row for the same event or a second reversal of the same row is refused by a unique
     * key: the caller's transaction then rolls back.
     *
     * @throws DatabaseError
     */
    public function insert(LedgerRow $row): void
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'INSERT INTO %i (_id, profile_id, amount, xpAmount, type, source, reference_id, description, '
                . "created_at, event_id, subject_key, reverses_id) VALUES (%s, %s, %d, %d, %s, %s, NULLIF(%s, ''), "
                . "NULLIF(%s, ''), %s, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''))",
                $table,
                $row->id,
                $row->profileId,
                $row->amount,
                $row->xpAmount,
                $row->type,
                $row->source,
                (string) $row->referenceId,
                (string) $row->description,
                $row->createdAt,
                (string) $row->eventId,
                (string) $row->subjectKey,
                (string) $row->reversesId
            ),
            $table,
            'insert into'
        );
    }

    /**
     * How many EARN rows of this action type the member has between two instants (`[from, to)`): a site day, for
     * its daily cap. Rows written earlier in the same transaction count.
     *
     * @throws DatabaseError
     */
    public function earnedBetween(string $profileId, string $actionType, string $from, string $to): int
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS earned FROM %i WHERE profile_id = %s AND source = %s AND created_at >= %s '
                . 'AND created_at < %s AND type = %s',
                $table,
                $profileId,
                $actionType,
                $from,
                $to,
                LedgerRow::EARN
            ),
            $table
        );

        return (int) ($row['earned'] ?? 0);
    }

    /**
     * A row by id.
     *
     * @throws DatabaseError
     */
    public function find(string $id): ?LedgerRow
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $row = $this->row($wpdb->prepare('SELECT * FROM %i WHERE _id = %s', $table, $id), $table);

        return null === $row ? null : LedgerRow::fromRow($row);
    }

    /**
     * Whether a row was reversed already.
     *
     * @throws DatabaseError
     */
    public function isReversed(string $id): bool
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;

        return null !== $this->row(
            $wpdb->prepare('SELECT _id FROM %i WHERE reverses_id = %s', $table, $id),
            $table
        );
    }

    /**
     * The member's newest EARN row of a subject that nothing reversed: what a revoke cancels when its grant event
     * was pruned (§4.3). Two statements, not a self-join: the test suite's temporary tables cannot be opened twice
     * in one query.
     *
     * @throws DatabaseError
     */
    public function unreversedEarn(string $profileId, string $subjectKey): ?LedgerRow
    {
        $table = $this->table(GamificationTables::LEDGERS);
        $wpdb = $this->db;
        $earned = array_map(
            static fn (array $row): LedgerRow => LedgerRow::fromRow($row),
            $this->rows(
                $wpdb->prepare(
                    'SELECT * FROM %i WHERE subject_key = %s AND profile_id = %s AND type = %s '
                    . 'ORDER BY created_at DESC, _id DESC LIMIT 20',
                    $table,
                    $subjectKey,
                    $profileId,
                    LedgerRow::EARN
                ),
                $table
            )
        );
        if ([] === $earned) {
            return null;
        }
        $ids = array_map(static fn (LedgerRow $row): string => $row->id, $earned);
        $reversed = array_map(
            static fn (array $row): string => (string) $row['reverses_id'],
            $this->rows(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one per id.
                $wpdb->prepare(
                    'SELECT reverses_id FROM %i WHERE reverses_id IN ('
                    . implode(', ', array_fill(0, count($ids), '%s')) . ')',
                    $table,
                    ...$ids
                ),
                $table
            )
        );
        foreach ($earned as $row) {
            if (!in_array($row->id, $reversed, true)) {
                return $row;
            }
        }

        return null;
    }
}
