<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Jobs;

use Closure;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobHandler;
use Quelora\Comments\Infrastructure\Jobs\JobQueue;
use Quelora\Comments\Infrastructure\Jobs\JobRecord;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobRepository;
use Quelora\Comments\Infrastructure\Jobs\JobRunner;
use Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository\RepositoryTestCase;

/**
 * Builds the queue against the real table, with the test clock and a registry the test fills.
 */
abstract class JobTestCase extends RepositoryTestCase
{
    protected JobRegistry $registry;

    public function set_up(): void
    {
        parent::set_up();
        $this->registry = new JobRegistry();
    }

    protected function jobs(): JobRepository
    {
        return new JobRepository($this->db(), $this->tables);
    }

    protected function queue(): JobQueue
    {
        return new JobQueue($this->jobs(), $this->registry, $this->ids, $this->clock);
    }

    protected function runner(int $budgetMs = JobRunner::BUDGET_MS): JobRunner
    {
        return new JobRunner($this->jobs(), $this->registry, $this->clock, $budgetMs);
    }

    /**
     * A handler that runs the closure.
     *
     * @param Closure(array<mixed>, Deadline): void $work
     */
    protected static function handler(Closure $work): JobHandler
    {
        return new class ($work) implements JobHandler {
            /**
             * @param Closure(array<mixed>, Deadline): void $work
             */
            public function __construct(private Closure $work)
            {
            }

            public function handle(array $payload, Deadline $deadline): void
            {
                ($this->work)($payload, $deadline);
            }
        };
    }

    protected function job(string $id): JobRecord
    {
        $job = $this->jobs()->findById($id);
        $this->assertNotNull($job);

        return $job;
    }
}
