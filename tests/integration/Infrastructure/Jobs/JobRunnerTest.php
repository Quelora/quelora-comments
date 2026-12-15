<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Infrastructure\Jobs\JobRecord;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Jobs\RetryLater;
use Quelora\Comments\Infrastructure\Jobs\UnknownJobType;
use RuntimeException;

/**
 * Covers the queue: enqueueing, running, retries with backoff, the time budget, claims under concurrency, abandoned
 * jobs and the clean-up of finished ones.
 */
final class JobRunnerTest extends JobTestCase
{
    /**
     * Payloads received by the `test.ok` handler.
     *
     * @var list<array<mixed>>
     */
    private array $received = [];

    public function set_up(): void
    {
        parent::set_up();
        $this->registry->register('test.ok', self::handler(function (array $payload): void {
            $this->received[] = $payload;
        }));
        $this->registry->register('test.fail', self::handler(static function (): void {
            throw new RuntimeException('Synthetic failure');
        }), 3);
    }

    public function test_an_enqueued_job_runs_once(): void
    {
        $id = $this->queue()->enqueue('test.ok', ['postId' => 'abc', 'list' => [1, 2]]);

        $queued = $this->job($id);
        $this->assertSame(JobStatus::PENDING, $queued->status);
        $this->assertSame(0, $queued->attempts);
        $this->assertSame(5, $queued->maxAttempts);
        $this->assertSame($this->now(), $queued->runAfter);
        $this->assertNull($queued->startedAt);

        $this->clock->advance(5);
        $this->assertSame(1, $this->runner()->run());
        $this->assertSame([['postId' => 'abc', 'list' => [1, 2]]], $this->received);
        $done = $this->job($id);
        $this->assertSame(JobStatus::SUCCESS, $done->status);
        $this->assertSame(1, $done->attempts);
        $this->assertNull($done->lockedUntil);
        $this->assertNull($done->lastError);
        $this->assertSame($this->now(), $done->startedAt);

        $this->assertSame(0, $this->runner()->run());
        $this->assertCount(1, $this->received);
    }

    public function test_a_delayed_job_waits_for_its_time(): void
    {
        $this->queue()->enqueue('test.ok', [], 5000);

        $this->assertSame(0, $this->runner()->run());
        $this->clock->advance(5000);
        $this->assertSame(1, $this->runner()->run());
    }

    public function test_an_unknown_type_cannot_be_enqueued(): void
    {
        $this->expectException(UnknownJobType::class);

        $this->queue()->enqueue('test.missing');
    }

    public function test_a_failing_job_retries_with_exponential_backoff_and_then_fails(): void
    {
        $id = $this->queue()->enqueue('test.fail');

        $this->runner()->run();
        $first = $this->job($id);
        $this->assertSame(JobStatus::PENDING, $first->status);
        $this->assertSame(1, $first->attempts);
        $this->assertSame(SqlDateTime::fromMilliseconds($this->clock->now + 60_000), $first->runAfter);
        $this->assertSame('RuntimeException: Synthetic failure', $first->lastError);
        $this->assertNull($first->lockedUntil);

        $this->assertSame(0, $this->runner()->run(), 'Not before the backoff.');
        $this->clock->advance(59_999);
        $this->assertSame(0, $this->runner()->run());
        $this->clock->advance(1);
        $this->assertSame(1, $this->runner()->run());
        $second = $this->job($id);
        $this->assertSame(2, $second->attempts);
        $this->assertSame(SqlDateTime::fromMilliseconds($this->clock->now + 120_000), $second->runAfter);

        $this->clock->advance(120_000);
        $this->assertSame(1, $this->runner()->run());
        $failed = $this->job($id);
        $this->assertSame(JobStatus::FAILED, $failed->status);
        $this->assertSame(3, $failed->attempts);
        $this->assertSame('RuntimeException: Synthetic failure', $failed->lastError);

        $this->clock->advance(86_400_000);
        $this->assertSame(0, $this->runner()->run(), 'A failed job never runs again.');
    }

    public function test_the_runner_starts_no_job_after_its_budget(): void
    {
        $this->registry->register('test.slow', self::handler(function (): void {
            $this->clock->advance(8000);
        }));
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->queue()->enqueue('test.slow');
        }

        $this->assertSame(3, $this->runner(20_000)->run(), 'Started at 0, 8 and 16 s; none at 24 s.');

        $statuses = array_map(fn (string $id): string => $this->job($id)->status, $ids);
        $this->assertSame(
            [JobStatus::SUCCESS, JobStatus::SUCCESS, JobStatus::SUCCESS, JobStatus::PENDING, JobStatus::PENDING],
            $statuses
        );
        $this->assertSame(2, $this->runner(20_000)->run());
    }

    public function test_two_runners_never_take_the_same_job(): void
    {
        $id = $this->queue()->enqueue('test.ok');
        $now = $this->now();
        $lease = SqlDateTime::fromMilliseconds($this->clock->now + JobRunner::LEASE_MS);
        $seenByOther = $this->jobs()->dueIds($now, 10);

        $claimed = $this->jobs()->claim($id, $now, $lease);

        $this->assertNotNull($claimed);
        $this->assertSame([$id], $seenByOther, 'The other runner saw the job as due...');
        $this->assertNull($this->jobs()->claim($id, $now, $lease), '...but cannot claim it any more.');
        $this->assertSame([], $this->jobs()->dueIds($now, 10));
        $this->assertSame(0, $this->runner()->run());
        $this->assertSame([], $this->received);
    }

    public function test_a_runner_started_during_another_runs_only_the_other_jobs(): void
    {
        $nested = 0;
        $this->registry->register('test.nested', self::handler(function () use (&$nested): void {
            // A second runner starts while this job runs (WP-Cron fired again).
            $nested = $this->runner()->run();
        }));
        $outer = $this->queue()->enqueue('test.nested');
        $this->clock->advance(1);
        $inner = $this->queue()->enqueue('test.ok');

        $this->assertSame(1, $this->runner()->run());

        $this->assertSame(1, $nested, 'The second runner ran the other job only.');
        $this->assertCount(1, $this->received);
        $this->assertSame(1, $this->job($outer)->attempts);
        $this->assertSame(JobStatus::SUCCESS, $this->job($outer)->status);
        $this->assertSame(JobStatus::SUCCESS, $this->job($inner)->status);
    }

    public function test_the_job_of_a_dead_runner_is_taken_over_once_its_lease_expires(): void
    {
        $id = $this->queue()->enqueue('test.ok');
        $stale = $this->jobs()->claim(
            $id,
            $this->now(),
            SqlDateTime::fromMilliseconds($this->clock->now + JobRunner::LEASE_MS)
        );
        $this->assertNotNull($stale);

        $this->clock->advance(JobRunner::LEASE_MS);
        $this->assertSame(0, $this->runner()->run(), 'Leased up to and including its last millisecond.');
        $this->clock->advance(1);
        $this->assertSame(1, $this->runner()->run());

        $done = $this->job($id);
        $this->assertSame(JobStatus::SUCCESS, $done->status);
        $this->assertSame(2, $done->attempts);
        $this->assertSame($this->now(), $done->startedAt, 'The start is the attempt that took the job over.');
        $this->assertFalse(
            $this->jobs()->release($stale, JobStatus::FAILED, $this->now(), 'late'),
            'The runner that lost its claim cannot change the job.'
        );
        $this->assertSame(JobStatus::SUCCESS, $this->job($id)->status);
    }

    public function test_a_job_abandoned_on_its_last_attempt_fails(): void
    {
        $this->registry->register('test.once', self::handler(static function (): void {
        }), 1);
        $id = $this->queue()->enqueue('test.once');
        $this->jobs()->claim($id, $this->now(), SqlDateTime::fromMilliseconds($this->clock->now + 1000));

        $this->clock->advance(1001);
        $this->assertSame(0, $this->runner()->run());

        $failed = $this->job($id);
        $this->assertSame(JobStatus::FAILED, $failed->status);
        $this->assertSame('The job did not finish before its lock expired.', $failed->lastError);
        $this->assertNull($failed->lockedUntil);
    }

    public function test_a_job_whose_type_is_no_longer_registered_fails(): void
    {
        $id = $this->ids->generate();
        $this->jobs()->insert(new JobRecord(
            id: $id,
            type: 'test.removed',
            payload: [],
            status: JobStatus::PENDING,
            attempts: 0,
            maxAttempts: 5,
            runAfter: $this->now(),
            lockedUntil: null,
            lastError: null,
            createdAt: $this->now(),
            updatedAt: $this->now()
        ));

        $this->assertSame(1, $this->runner()->run());

        $this->assertSame(JobStatus::FAILED, $this->job($id)->status);
        $this->assertSame('No handler is registered for this type.', $this->job($id)->lastError);
    }

    public function test_enqueue_once_skips_a_type_already_waiting(): void
    {
        $first = $this->queue()->enqueueOnce('test.ok');

        $this->assertNotNull($first);
        $this->assertNull($this->queue()->enqueueOnce('test.ok'));
        $this->runner()->run();
        $this->assertNotNull($this->queue()->enqueueOnce('test.ok'), 'A finished job does not block the next one.');
    }

    public function test_finished_jobs_are_deleted_after_a_week(): void
    {
        $old = $this->queue()->enqueue('test.ok');
        $failedOld = $this->queue()->enqueue('test.fail', [], 0);
        $this->registry->register('test.later', self::handler(static function (): void {
        }));
        $this->runner()->run();
        $this->clock->advance(60_000);
        $this->runner()->run();
        $this->clock->advance(120_000);
        $this->runner()->run();
        $this->assertSame(JobStatus::FAILED, $this->job($failedOld)->status);
        $waiting = $this->queue()->enqueue('test.later', [], JobRunner::KEEP_FINISHED_MS * 2);

        $this->clock->advance(JobRunner::KEEP_FINISHED_MS - 180_000);
        $recent = $this->queue()->enqueue('test.ok');
        $this->runner()->run();
        $this->assertNotNull($this->jobs()->findById($old), 'Kept for exactly a week.');

        $this->clock->advance(180_001);
        $this->runner()->run();

        $this->assertNull($this->jobs()->findById($old));
        $this->assertNull($this->jobs()->findById($failedOld));
        $this->assertNotNull($this->jobs()->findById($recent));
        $this->assertSame(JobStatus::PENDING, $this->job($waiting)->status);
    }

    public function test_a_paused_type_waits_without_spending_its_attempts(): void
    {
        $paused = true;
        $this->registry->pauseWhile(static function () use (&$paused): bool {
            return $paused;
        }, ['test.ok']);
        $waiting = $this->queue()->enqueue('test.ok', ['n' => 1]);
        $other = $this->queue()->enqueue('test.fail');

        $this->assertSame(1, $this->runner()->run(), 'Only the other type ran.');
        $this->assertSame(JobStatus::PENDING, $this->job($waiting)->status);
        $this->assertSame(0, $this->job($waiting)->attempts);
        $this->assertSame(1, $this->job($other)->attempts);

        $paused = false;
        $this->assertSame(1, $this->runner()->run());
        $this->assertSame(JobStatus::SUCCESS, $this->job($waiting)->status);
    }

    public function test_a_job_that_pauses_its_type_stops_the_next_ones_of_the_run(): void
    {
        $paused = false;
        $this->registry->pauseWhile(static function () use (&$paused): bool {
            return $paused;
        }, ['test.pausing']);
        $this->registry->register('test.pausing', self::handler(static function () use (&$paused): void {
            $paused = true;
            throw new RuntimeException('Refused');
        }));
        $first = $this->queue()->enqueue('test.pausing');
        $second = $this->queue()->enqueue('test.pausing');

        $this->assertSame(1, $this->runner()->run());

        $this->assertSame(1, $this->job($first)->attempts);
        $this->assertSame(0, $this->job($second)->attempts);
    }

    public function test_a_retry_later_failure_waits_at_least_its_delay(): void
    {
        $this->registry->register('test.limited', self::handler(static function (): void {
            throw new RetryLater(300_000, new RuntimeException('Too many requests'));
        }));
        $this->registry->register('test.brief', self::handler(static function (): void {
            throw new RetryLater(2_000, new RuntimeException('Briefly limited'));
        }));
        $limited = $this->queue()->enqueue('test.limited');
        $brief = $this->queue()->enqueue('test.brief');

        $this->runner()->run();

        $this->assertSame(SqlDateTime::fromMilliseconds($this->clock->now + 300_000), $this->job($limited)->runAfter);
        $this->assertSame('RuntimeException: Too many requests', $this->job($limited)->lastError, 'The cause.');
        $this->assertSame(
            SqlDateTime::fromMilliseconds($this->clock->now + 60_000),
            $this->job($brief)->runAfter,
            'Never sooner than the backoff.'
        );
    }

    public function test_the_state_of_some_types_and_a_retry_by_hand(): void
    {
        $this->queue()->enqueue('test.ok', [], 10_000);
        $failing = $this->queue()->enqueue('test.fail');
        $this->runner()->run();

        $this->assertSame(
            [
                'test.fail' => ['pending' => 0, 'retrying' => 1, 'running' => 0, 'failed' => 0],
                'test.ok' => ['pending' => 1, 'retrying' => 0, 'running' => 0, 'failed' => 0],
                'test.none' => ['pending' => 0, 'retrying' => 0, 'running' => 0, 'failed' => 0],
            ],
            $this->jobs()->stateOf(['test.fail', 'test.ok', 'test.none'])
        );

        $this->assertSame(1, $this->queue()->retryNow('test.fail'));
        $this->assertSame(1, $this->runner()->run(), 'Due at once, not after the backoff.');
        $this->assertSame(2, $this->job($failing)->attempts);
        $this->clock->advance(120_000);
        $this->runner()->run();
        $this->assertSame(
            ['pending' => 0, 'retrying' => 0, 'running' => 0, 'failed' => 1],
            $this->jobs()->stateOf(['test.fail'])['test.fail']
        );
    }
}
