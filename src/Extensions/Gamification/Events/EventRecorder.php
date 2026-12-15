<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Events;

use Closure;
use Quelora\Comments\Extensions\Events\DomainEvent;
use Quelora\Comments\Infrastructure\Database\DatabaseError;

/**
 * The extension's listener (specs/gamification.md §4.2): after the core's commit it records what a domain event is
 * worth with one `INSERT IGNORE`, keyed by the event's id, and nothing else; the tick does the work later. It reads
 * nothing (the event carries the members' ban flags and account links) and records nothing in cloud mode, where the
 * cloud owns the community data (§10.1). A failure is thrown to the core's guard, which logs it; the member's request
 * goes on.
 */
final class EventRecorder
{
    /** @var Closure(): bool */
    private Closure $cloud;

    /**
     * @param EventMapper    $mapper What an event is worth.
     * @param EventQueue     $queue  Where it goes.
     * @param Closure(): bool $cloud Whether the site is in cloud mode (an autoloaded option, read already).
     */
    public function __construct(private EventMapper $mapper, private EventQueue $queue, Closure $cloud)
    {
        $this->cloud = $cloud;
    }

    /**
     * Records one delivered domain event.
     *
     * @throws DatabaseError
     */
    public function record(DomainEvent $event): void
    {
        if (($this->cloud)()) {
            return;
        }
        $this->queue->record($this->mapper->map($event));
    }
}
