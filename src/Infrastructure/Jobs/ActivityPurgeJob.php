<?php

/**
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Quelora\Comments\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Clock;
use Quelora\Comments\Infrastructure\Database\DatabaseError;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;

/**
 * The daily activity purge (specs/data-model.md §13.1), which replaces the original's 30-day TTL index: deletes
 * activities older than 30 days in batches of 1,000 until a batch comes back short or the run's budget is spent.
 * What a late purge leaves behind stays invisible, because the feed filters on the same 30 days.
 */
final class ActivityPurgeJob implements JobHandler
{
    public const TYPE = 'activity-purge';

    private const BATCH = 1000;

    /**
     * @param ActivityRepository $activities Activity storage.
     * @param Clock              $clock      Time source for the cut-off.
     * @param int                $batch      Rows deleted per statement.
     */
    public function __construct(
        private ActivityRepository $activities,
        private Clock $clock,
        private int $batch = self::BATCH
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseError
     */
    public function handle(array $payload, Deadline $deadline): void
    {
        $before = SqlDateTime::fromMilliseconds($this->clock->milliseconds() - ActivityRepository::RETENTION_MS);
        do {
            $deleted = $this->activities->deleteCreatedBefore($before, $this->batch);
        } while ($deleted >= $this->batch && !$deadline->passed());
    }
}
