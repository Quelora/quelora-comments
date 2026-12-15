<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Extensions\Gamification\Engine;

use Closure;
use Quelora\Comments\Extensions\Gamification\Events\EventQueue;
use Quelora\Comments\Extensions\Gamification\Events\QueuedEvent;
use Quelora\Comments\Extensions\Gamification\Quests\QuestStore;
use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Settings\OptionStore;
use Throwable;

/**
 * The `gamification-tick` job (specs/gamification.md §4.4): applies the pending events of the queue in batches, one
 * transaction per member, until the batch is done or the runner's budget is nearly spent; what is left waits for the
 * next minute. It is registered with a due check (dueCheck()), so a minute without pending events queues no job at
 * all, and both the check and the job do nothing in cloud mode (§10.1), where the core's pause of local maintenance
 * does not reach extension jobs.
 *
 * A member whose events fail is rolled back and reported; the others go on, and that member's events are tried
 * again at the next run. Once a site day, processed events older than 400 days are deleted.
 */
final class TickJob implements JobHandler
{
    public const TYPE = 'gamification-tick';

    /** Attempts of a failed run (the next minute queues a new one anyway). */
    public const MAX_ATTEMPTS = 3;

    /** Events read per run. */
    public const BATCH = 500;

    /** Processed events are kept this long, so revokes find their grants. */
    public const KEEP_DAYS = 400;

    /** Events deleted per daily prune. */
    public const PRUNE_LIMIT = 5000;

    /** The site day of the last prune (not autoloaded: only the tick reads it). */
    public const PRUNED_OPTION = 'quelora_gamification_pruned_on';

    /** @var Closure(): bool */
    private Closure $cloud;

    /** @var Closure(string): void */
    private Closure $report;

    /**
     * @param Closure(): bool       $cloud  Whether the site is in cloud mode.
     * @param Closure(string): void $report Receives a line about a member whose events failed (no personal data).
     */
    public function __construct(
        private EventQueue $queue,
        private Catalog $catalog,
        private QuestStore $quests,
        private MemberEvents $members,
        private SiteCalendar $calendar,
        private Clock $clock,
        private OptionStore $options,
        Closure $cloud,
        Closure $report,
        private int $batch = self::BATCH
    ) {
        $this->cloud = $cloud;
        $this->report = $report;
    }

    /**
     * The due check: whether a run has work. One indexed read; nothing in cloud mode.
     *
     * @throws DatabaseError
     */
    public function due(): bool
    {
        return !($this->cloud)() && $this->queue->hasPending();
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError When the batch or the catalog cannot be read (the queue retries the run).
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        if (($this->cloud)()) {
            return;
        }
        $events = $this->queue->pending($this->batch);
        if ([] !== $events) {
            $now = SqlDateTime::fromMilliseconds($this->clock->milliseconds());
            $run = new Run(
                $now,
                $this->calendar->month($now),
                $this->catalog->activeRules(),
                $this->catalog->ladder(),
                $this->quests->active()
            );
            foreach (self::byMember($events) as $profileId => $own) {
                if ($deadline->passed()) {
                    break;
                }
                try {
                    $this->members->apply((string) $profileId, $own, $run);
                } catch (Throwable $failure) {
                    ($this->report)(sprintf(
                        'Quelora Comments: gamification tick: the events of a member were not applied (%s)',
                        get_class($failure)
                    ));
                }
            }
        }
        $this->prune();
    }

    /**
     * Groups events by member, keeping their order.
     *
     * @param list<QueuedEvent> $events
     * @return array<string, list<QueuedEvent>>
     */
    public static function byMember(array $events): array
    {
        $members = [];
        foreach ($events as $event) {
            $members[$event->profileId][] = $event;
        }

        return $members;
    }

    /**
     * Deletes old processed events, at most once per site day.
     *
     * @throws DatabaseError
     */
    private function prune(): void
    {
        $now = $this->clock->milliseconds();
        $today = $this->calendar->day(SqlDateTime::fromMilliseconds($now));
        if ($today === $this->options->get(self::PRUNED_OPTION)) {
            return;
        }
        $this->queue->prune(SqlDateTime::fromMilliseconds($now - self::KEEP_DAYS * 86_400_000), self::PRUNE_LIMIT);
        $this->options->set(self::PRUNED_OPTION, $today, false);
    }
}
