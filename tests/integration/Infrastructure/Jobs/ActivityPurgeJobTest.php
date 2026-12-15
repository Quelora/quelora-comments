<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Activities\ActivityRepository;
use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Jobs\ActivityPurgeJob;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;

/**
 * Covers the daily activity purge (specs/data-model.md §13.1): only activities older than 30 days go, in batches,
 * within the run's budget.
 */
final class ActivityPurgeJobTest extends JobTestCase
{
    public function test_only_activities_older_than_30_days_are_deleted(): void
    {
        $now = $this->clock->now;
        $tooOld = $this->activityAt($now - ActivityRepository::RETENTION_MS - 1);
        $ancient = $this->activityAt($now - 400 * 86_400_000);
        $exactly30Days = $this->activityAt($now - ActivityRepository::RETENTION_MS);
        $recent = $this->activityAt($now - 29 * 86_400_000);
        $new = $this->activityAt($now);

        $this->purge()->handle([], Deadline::in($this->clock, 20_000));

        $this->assertNull($this->activities()->findById($tooOld));
        $this->assertNull($this->activities()->findById($ancient));
        $this->assertNotNull($this->activities()->findById($exactly30Days));
        $this->assertNotNull($this->activities()->findById($recent));
        $this->assertNotNull($this->activities()->findById($new));
    }

    public function test_deletes_in_batches_until_a_short_batch(): void
    {
        $old = [];
        for ($i = 0; $i < 5; $i++) {
            $old[] = $this->activityAt($this->clock->now - ActivityRepository::RETENTION_MS - 1000 - $i);
        }

        $this->purge(2)->handle([], Deadline::in($this->clock, 20_000));

        foreach ($old as $id) {
            $this->assertNull($this->activities()->findById($id));
        }
    }

    public function test_stops_when_the_budget_is_spent(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->activityAt($this->clock->now - ActivityRepository::RETENTION_MS - 1000 - $i);
        }

        $this->purge(2)->handle([], Deadline::in($this->clock, 0));

        $this->assertSame(3, $this->countOld(), 'One batch, then the deadline.');
    }

    public function test_runs_from_the_queue(): void
    {
        $this->registry->register(ActivityPurgeJob::TYPE, $this->purge());
        $this->activityAt($this->clock->now - ActivityRepository::RETENTION_MS - 1);
        $id = $this->queue()->enqueueOnce(ActivityPurgeJob::TYPE);
        $this->assertNotNull($id);

        $this->runner()->run();

        $this->assertSame(JobStatus::SUCCESS, $this->job($id)->status);
        $this->assertSame(0, $this->countOld());
    }

    private function purge(int $batch = 1000): ActivityPurgeJob
    {
        return new ActivityPurgeJob($this->activities(), $this->clock, $batch);
    }

    /**
     * Stores an activity created at the given instant; returns its id.
     */
    private function activityAt(int $milliseconds): string
    {
        // The table has no foreign keys: the purge looks at dates only, so no profile is needed.
        $id = $this->ids->generate();
        $this->activities()->insert(new ActivityRecord(
            id: $id,
            author: hash('sha256', $id),
            targetProfileId: $this->ids->generate(),
            profileId: $this->ids->generate(),
            authorUsername: 'actor',
            actionType: 'like',
            createdAt: SqlDateTime::fromMilliseconds($milliseconds)
        ));

        return $id;
    }

    private function countOld(): int
    {
        $wpdb = $this->db();
        $cutoff = SqlDateTime::fromMilliseconds($this->clock->now - ActivityRepository::RETENTION_MS);

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE created_at < %s',
            $this->tables->name('quelora_activities'),
            $cutoff
        ));
    }
}
