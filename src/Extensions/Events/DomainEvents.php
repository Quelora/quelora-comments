<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Events;

use Closure;
use Quelora\Comments\Extensions\ExtensionPoints;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Database\Transaction;
use Quelora\Comments\Infrastructure\Id\ObjectIdGenerator;

/**
 * Raises the core's domain events (DomainEvent) for the enabled extensions, after the commit of the write that
 * caused them (specs/gamification.md §11.1 item 2).
 *
 * The writers raise an event where the write happens, inside its transaction when it has one; the event waits for
 * the outermost commit of that transaction (Transaction::afterCommit()) and is dropped when it rolls back, so a
 * listener never hears of a write that did not happen, and hears of each one once. A write outside a transaction is
 * already committed when it returns: its event is delivered at once.
 *
 * With nobody listening to a type, raise() returns at once: the event is not built, so the core runs the queries it
 * runs without extensions. An event is built when delivered: its id and time are taken then, and whatever its
 * builder reads (a target profile) is read after the commit. A builder that fails is reported and its event
 * dropped; a listener that fails is reported (ExtensionPoints).
 *
 * One instance per Transaction: the writers that share a transaction share it, so the deferral sees their work.
 */
final class DomainEvents
{
    /** @var Closure(string): ?EventMember */
    private Closure $members;

    /**
     * @param ExtensionPoints                   $points      The listeners.
     * @param Transaction                       $transaction The transaction the writers use.
     * @param ObjectIdGenerator                 $ids         Event ids.
     * @param Clock                             $clock       Event times.
     * @param Closure(string): ?EventMember $members     A profile by id as an event member, or null when it does not
     *                                                   exist (one primary key read).
     */
    public function __construct(
        private ExtensionPoints $points,
        private Transaction $transaction,
        private ObjectIdGenerator $ids,
        private Clock $clock,
        Closure $members
    ) {
        $this->members = $members;
    }

    /**
     * The events of writers on this transaction, reading the members they did not load from the profiles table.
     */
    public static function withProfiles(
        ExtensionPoints $points,
        Transaction $transaction,
        ObjectIdGenerator $ids,
        Clock $clock,
        ProfileRepository $profiles
    ): self {
        return new self(
            $points,
            $transaction,
            $ids,
            $clock,
            static function (string $profileId) use ($profiles): ?EventMember {
                $profile = $profiles->findById($profileId);

                return null === $profile ? null : EventMember::of($profile);
            }
        );
    }

    /**
     * The event member of a profile the writer did not load, for a builder: read when the event is delivered, so only
     * when an extension listens.
     *
     * @throws DatabaseError
     */
    public function member(string $profileId): ?EventMember
    {
        return ($this->members)($profileId);
    }

    /**
     * Whether an event of this type would reach a listener.
     */
    public function listening(string $type): bool
    {
        return $this->points->hasListeners($type);
    }

    /**
     * Raises an event of this type, built by `$build` with its id and time once the write is committed.
     *
     * @param string                                    $type  A DomainEvent type.
     * @param Closure(string, string): DomainEvent $build Receives the id and `occurredAt`.
     */
    public function raise(string $type, Closure $build): void
    {
        if (!$this->points->hasListeners($type)) {
            return;
        }
        $this->transaction->afterCommit(function () use ($type, $build): void {
            $event = $this->points->guard('core', 'building a ' . $type . ' event', fn (): DomainEvent => $build(
                $this->ids->generate(),
                SqlDateTime::fromMilliseconds($this->clock->milliseconds())
            ), null);
            if (null !== $event) {
                $this->points->deliver($event);
            }
        });
    }
}
