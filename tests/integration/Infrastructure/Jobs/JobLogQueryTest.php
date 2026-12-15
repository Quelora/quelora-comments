<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Jobs;

use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobLogQuery;
use Quelora\Comments\Infrastructure\Jobs\JobRecord;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use RuntimeException;

/**
 * Covers the runs the jobs screen lists: only started jobs, newest start first, filtered by type and status, paged.
 */
final class JobLogQueryTest extends JobTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $db = $this->db();
        $db->query($db->prepare('DELETE FROM %i', $this->tables->name(TableRegistry::JOBS)));
        $this->registry->register('test.ok', self::handler(static function (): void {
        }));
        $this->registry->register('test.other', self::handler(static function (): void {
        }));
        $this->registry->register('test.fail', self::handler(static function (): void {
            throw new RuntimeException('Synthetic failure');
        }), 1);
    }

    public function test_only_started_jobs_are_runs_newest_start_first(): void
    {
        $first = $this->runOne('test.ok');
        $second = $this->runOne('test.fail');
        $third = $this->runOne('test.other');
        $this->queue()->enqueue('test.ok', [], 60_000);

        $runs = $this->query()->page(null, [], 0, 10);

        $this->assertSame([$third, $second, $first], self::ids($runs));
        $this->assertSame(3, $this->query()->count(null, []));
        $this->assertSame([$second], self::ids($this->query()->page(null, [], 1, 1)));
    }

    public function test_runs_filter_by_type_and_status(): void
    {
        $ok = $this->runOne('test.ok');
        $failed = $this->runOne('test.fail');
        $other = $this->runOne('test.other');

        $this->assertSame([$ok], self::ids($this->query()->page('test.ok', [], 0, 10)));
        $this->assertSame(1, $this->query()->count('test.ok', []));
        $this->assertSame([$failed], self::ids($this->query()->page(null, [JobStatus::FAILED], 0, 10)));
        $this->assertSame(
            [$other, $failed, $ok],
            self::ids($this->query()->page(null, [JobStatus::FAILED, JobStatus::SUCCESS], 0, 10))
        );
        $this->assertSame(3, $this->query()->count(null, [JobStatus::FAILED, JobStatus::SUCCESS]));
        $this->assertSame(0, $this->query()->count('test.other', [JobStatus::FAILED]));
    }

    public function test_the_latest_run_of_a_type(): void
    {
        $this->assertNull($this->query()->latest('test.ok'));
        $this->runOne('test.ok');
        $latest = $this->runOne('test.ok');

        $this->assertSame($latest, $this->query()->latest('test.ok')?->id);
        $this->assertNull($this->query()->latest('test.other'));
    }

    private function query(): JobLogQuery
    {
        return new JobLogQuery($this->db(), $this->tables);
    }

    /**
     * Enqueues a job of the type and runs the queue a second later; returns the job's id.
     */
    private function runOne(string $type): string
    {
        $this->clock->advance(1000);
        $id = $this->queue()->enqueue($type);
        $this->assertSame(1, $this->runner()->run());

        return $id;
    }

    /**
     * @param list<JobRecord> $runs
     * @return list<string>
     */
    private static function ids(array $runs): array
    {
        return array_map(static fn (JobRecord $run): string => $run->id, $runs);
    }
}
