<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Events;

use Quelora\Comments\Extensions\Gamification\GamificationTables;
use Quelora\Comments\Extensions\Gamification\TableAccess;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * `quelora_gamification_events` (specs/gamification.md §3.11): the local queue that replaces the cloud's Redis list.
 * The listener inserts, the tick reads the pending rows in order and marks each one processed in the transaction
 * that applies it; processed grants are how a revoke finds what to cancel (§4.3).
 */
final class EventQueue extends TableAccess
{
    /**
     * Records the rows of one domain event with one `INSERT IGNORE`: a row already recorded (the same event
     * delivered again) is left as it is.
     *
     * @param list<QueuedEvent> $events
     * @throws DatabaseError
     */
    public function record(array $events): void
    {
        if ([] === $events) {
            return;
        }
        $table = $this->table(GamificationTables::EVENTS);
        $arguments = [$table];
        foreach ($events as $event) {
            array_push(
                $arguments,
                $event->id,
                $event->actionType,
                $event->kind,
                $event->profileId,
                $event->subjectKey,
                (string) $event->referenceId,
                $event->occurredAt
            );
        }
        $wpdb = $this->db;
        $this->write(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- seven per row, above.
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (_id, action_type, kind, profile_id, subject_key, reference_id, occurred_at) '
                . 'VALUES ' . implode(', ', array_fill(0, count($events), "(%s, %s, %s, %s, %s, NULLIF(%s, ''), %s)")),
                $arguments
            ),
            $table,
            'insert into'
        );
    }

    /**
     * Whether any event waits: the tick's due check, one indexed read (`KEY pending`).
     *
     * @throws DatabaseError
     */
    public function hasPending(): bool
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;

        return null !== $this->row(
            $wpdb->prepare('SELECT 1 AS pending FROM %i WHERE processed_at IS NULL LIMIT 1', $table),
            $table
        );
    }

    /**
     * The oldest pending events, by occurrence then id.
     *
     * @return list<QueuedEvent>
     * @throws DatabaseError
     */
    public function pending(int $limit): array
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;
        $rows = $this->rows(
            $wpdb->prepare(
                'SELECT _id, action_type, kind, profile_id, subject_key, reference_id, occurred_at FROM %i '
                . 'WHERE processed_at IS NULL ORDER BY occurred_at, _id LIMIT %d',
                $table,
                max(1, $limit)
            ),
            $table
        );

        return array_map(static fn (array $row): QueuedEvent => QueuedEvent::fromRow($row), $rows);
    }

    /**
     * The newest live grant of a subject: processed, not reversed. Null when there is none.
     *
     * @return array{id: string, outcome: Outcome}|null
     * @throws DatabaseError
     */
    public function liveGrant(string $subjectKey): ?array
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;
        $row = $this->row(
            $wpdb->prepare(
                'SELECT _id, outcome FROM %i WHERE subject_key = %s AND kind = %s AND processed_at IS NOT NULL '
                . 'AND reversed_at IS NULL ORDER BY occurred_at DESC, _id DESC LIMIT 1',
                $table,
                $subjectKey,
                QueuedEvent::GRANT
            ),
            $table
        );

        return null === $row
            ? null
            : ['id' => (string) $row['_id'], 'outcome' => Outcome::fromJson((string) ($row['outcome'] ?? ''))];
    }

    /**
     * Marks a pending event processed with what applying it did. Returns false when it was not pending any more
     * (another run applied it), so the caller rolls its work back.
     *
     * @throws DatabaseError
     */
    public function markProcessed(string $id, string $at, Outcome $outcome): bool
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;

        return 1 === $this->write(
            $wpdb->prepare(
                'UPDATE %i SET processed_at = %s, outcome = %s WHERE _id = %s AND processed_at IS NULL',
                $table,
                $at,
                $outcome->toJson(),
                $id
            ),
            $table,
            'update'
        );
    }

    /**
     * Marks a grant reversed, so no later revoke cancels it twice.
     *
     * @throws DatabaseError
     */
    public function markReversed(string $id, string $at): void
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;
        $this->write(
            $wpdb->prepare(
                'UPDATE %i SET reversed_at = %s WHERE _id = %s AND reversed_at IS NULL',
                $table,
                $at,
                $id
            ),
            $table,
            'update'
        );
    }

    /**
     * Deletes up to `$limit` events processed before the instant; returns how many.
     *
     * @param string $before `datetime(3)` UTC.
     * @throws DatabaseError
     */
    public function prune(string $before, int $limit): int
    {
        $table = $this->table(GamificationTables::EVENTS);
        $wpdb = $this->db;

        return $this->write(
            $wpdb->prepare(
                'DELETE FROM %i WHERE processed_at IS NOT NULL AND processed_at < %s LIMIT %d',
                $table,
                $before,
                max(1, $limit)
            ),
            $table,
            'delete from'
        );
    }
}
