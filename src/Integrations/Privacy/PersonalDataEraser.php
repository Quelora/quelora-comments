<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Integrations\Privacy;

use Closure;
use Quelora\Comments\Domain\Privacy\MemberErasure;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Extensions\Events\DomainEvents;
use Quelora\Comments\Extensions\Events\EventMember;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\RowNotFound;
use WP_Error;

/**
 * The plugin's personal data eraser (Tools → Erase Personal Data): WordPress calls it with the request's e-mail
 * address and page 1, 2, … until it answers `done`.
 *
 * Each page erases one batch (MemberErasure); the page number is not needed because every batch starts with what is
 * left. A storage failure answers a WP_Error, which WordPress shows, and the request can be run again: nothing is
 * erased twice.
 */
final class PersonalDataEraser
{
    /** @var Closure(string): void */
    private Closure $log;

    /**
     * @param MemberLookup          $members The member of the request.
     * @param MemberErasure         $erasure The erasure, batch by batch.
     * @param Closure(string): void $log     Receives a failure's message (no personal data in it).
     * @param DomainEvents|null     $events  The extensions' domain events (PROFILE_ERASED when the profile is
     *                                       anonymized, once); null for none.
     */
    public function __construct(
        private MemberLookup $members,
        private MemberErasure $erasure,
        Closure $log,
        private ?DomainEvents $events = null
    ) {
        $this->log = $log;
    }

    /**
     * The eraser callback.
     *
     * @param string $email The request's e-mail address.
     * @param int    $page  The page WordPress asks for (from 1); unused, see the class description.
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
     */
    public function erase(string $email, int $page = 1): array|WP_Error
    {
        unset($page);
        try {
            $member = $this->members->byEmail($email);
            if (null === $member) {
                return self::response(false, false, true);
            }
            $result = $this->erasure->erase($member->profile, $member->userId);
            if ($result->anonymized) {
                $erased = EventMember::of($member->profile);
                $this->events?->raise(
                    DomainEvent::PROFILE_ERASED,
                    static fn (string $id, string $at): DomainEvent => new DomainEvent(
                        $id,
                        DomainEvent::PROFILE_ERASED,
                        $at,
                        target: $erased
                    )
                );
            }
        } catch (DatabaseError | DuplicateRow | RowNotFound $failure) {
            ($this->log)('Quelora Comments: personal data erasure failed: ' . $failure->getMessage());

            return new WP_Error(
                'quelora_comments_erasure_failed',
                __('Quelora Comments could not erase this personal data. Run the erasure again.', 'quelora-comments')
            );
        }

        return self::response($result->removed, $result->done && $result->linkKept, $result->done);
    }

    /**
     * The response WordPress expects from an eraser.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    private static function response(bool $removed, bool $linkKept, bool $done): array
    {
        $messages = [];
        if ($linkKept) {
            $messages[] = __(
                'Quelora Comments kept the link between the account and its anonymized profile: the member is banned.',
                'quelora-comments'
            );
        }

        return [
            'items_removed' => $removed,
            'items_retained' => $linkKept,
            'messages' => $messages,
            'done' => $done,
        ];
    }
}
