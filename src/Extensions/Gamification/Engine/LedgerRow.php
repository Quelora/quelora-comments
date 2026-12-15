<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

/**
 * One movement of coins and XP, `quelora_gamification_ledgers` (specs/gamification.md §3.6). Append-only: a
 * correction is a new row that names the one it reverses.
 *
 * @immutable
 */
final class LedgerRow
{
    public const EARN = 'EARN';
    public const PENALTY = 'PENALTY';
    public const SPEND = 'SPEND';
    public const LEVEL_UP_REWARD = 'LEVEL_UP_REWARD';
    public const STREAK_BONUS = 'STREAK_BONUS';
    public const QUEST_REWARD = 'QUEST_REWARD';
    public const ADJUSTMENT = 'ADJUSTMENT';

    public const SOURCE_SYSTEM = 'SYSTEM';

    /** An administrator's adjustment or level assignment. */
    public const SOURCE_ADMIN = 'ADMIN';

    /** A member's own claim (streak and quest rewards). */
    public const SOURCE_USER_ACTION = 'USER_ACTION';

    /** A purchase in the shop. */
    public const SOURCE_SHOP = 'SHOP';

    /**
     * @param string      $id          `_id`.
     * @param string      $profileId   The member (`profile_id`).
     * @param int         $amount      Coins, signed.
     * @param int         $xpAmount    XP, signed.
     * @param string      $type        One of the type constants (the cloud's enum).
     * @param string      $source      `SYSTEM`, `ADMIN`, `SHOP`, `USER_ACTION`, or the action type of an EARN or
     *                                 PENALTY row.
     * @param string|null $referenceId The subject (comment, liked comment, post, level, …).
     * @param string|null $description Short English text for the history.
     * @param string      $createdAt   `datetime(3)` UTC; for EARN and PENALTY the event's time.
     * @param string|null $eventId     The queued event that wrote it (local; unique).
     * @param string|null $subjectKey  The event's subject key (local).
     * @param string|null $reversesId  For a reversal, the row it cancels (local; unique).
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public int $amount,
        public int $xpAmount,
        public string $type,
        public string $source,
        public ?string $referenceId,
        public ?string $description,
        public string $createdAt,
        public ?string $eventId = null,
        public ?string $subjectKey = null,
        public ?string $reversesId = null
    ) {
    }

    /**
     * A row read back.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn (string $column): ?string => null === ($row[$column] ?? null) ? null : (string) $row[$column];

        return new self(
            (string) $row['_id'],
            (string) $row['profile_id'],
            (int) $row['amount'],
            (int) $row['xpAmount'],
            (string) $row['type'],
            (string) $row['source'],
            $text('reference_id'),
            $text('description'),
            (string) $row['created_at'],
            $text('event_id'),
            $text('subject_key'),
            $text('reverses_id')
        );
    }
}
