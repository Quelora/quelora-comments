<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Events;

/**
 * One row of the extension's event queue, `quelora_gamification_events` (specs/gamification.md §3.11): something one
 * member earns (`grant`) or loses (`revoke`), recorded after the core's commit and applied later by the tick.
 *
 * @immutable
 */
final class QueuedEvent
{
    public const GRANT = 'grant';

    public const REVOKE = 'revoke';

    /**
     * @param string      $id          24 hexadecimal characters: the domain event's id, or a digest of it for a
     *                                 second row of the same event (EventMapper).
     * @param string      $actionType  An ActionType value.
     * @param string      $kind        GRANT or REVOKE.
     * @param string      $profileId   The member the row is for.
     * @param string      $subjectKey  sha256 of the action type and the subject (subjectKey()).
     * @param string|null $referenceId The ledger `reference_id` of what it earns.
     * @param string      $occurredAt  `datetime(3)` UTC: the domain event's delivery time.
     */
    public function __construct(
        public string $id,
        public string $actionType,
        public string $kind,
        public string $profileId,
        public string $subjectKey,
        public ?string $referenceId,
        public string $occurredAt
    ) {
    }

    /**
     * The key that ties a grant to its revokes (§4.3): one subject, one live grant.
     *
     * @param string $subject The comment, like or `<profile_id>:<post_id>` the action is about.
     */
    public static function subjectKey(string $actionType, string $subject): string
    {
        return hash('sha256', $actionType . '|' . $subject);
    }

    /**
     * Whether it is a grant.
     */
    public function isGrant(): bool
    {
        return self::GRANT === $this->kind;
    }

    /**
     * A row of the events table read back.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $reference = $row['reference_id'] ?? null;

        return new self(
            (string) $row['_id'],
            (string) $row['action_type'],
            (string) $row['kind'],
            (string) $row['profile_id'],
            (string) $row['subject_key'],
            null === $reference ? null : (string) $reference,
            (string) $row['occurred_at']
        );
    }
}
