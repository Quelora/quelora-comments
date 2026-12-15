<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Integrations\NativeComments;

use Closure;
use Quelora\Comments\Infrastructure\Database\TableRegistry;
use Quelora\Comments\Infrastructure\Jobs\Deadline;
use Quelora\Comments\Infrastructure\Jobs\JobRegistry;
use Quelora\Comments\Infrastructure\Jobs\JobStatus;
use Quelora\Comments\Infrastructure\Id\EntityId;
use Quelora\Comments\Integrations\NativeComments\ImportStatus;
use Quelora\Comments\Integrations\NativeComments\NativeImportJob;

/**
 * The `comments-import` job (stage 4.8): batches within the runner's budget, continuations, retries after a failed
 * batch, and the progress its triggers show.
 */
final class NativeImportJobTest extends NativeImportTestCase
{
    private NativeImportJob $job;

    /**
     * Removes the failure a test installed.
     */
    private ?Closure $failure = null;

    public function set_up(): void
    {
        parent::set_up();
        $this->registry = new JobRegistry();
        $this->job = new NativeImportJob($this->importer(), $this->queue(), 2);
        $this->registry->register(NativeImportJob::TYPE, $this->job);
    }

    public function tear_down(): void
    {
        if (null !== $this->failure) {
            remove_filter('query', $this->failure);
        }
        parent::tear_down();
    }

    public function test_a_job_out_of_time_continues_after_the_last_comment_it_read(): void
    {
        $post = $this->wpPost();
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = $this->nativeComment($post);
        }

        // A budget already spent: one batch, then the job hands over.
        $this->job->handle(NativeImportJob::payload(), Deadline::in($this->clock, 0));

        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertSame([['after' => $ids[1]]], $this->openPayloads());

        $this->runner()->run();

        $this->assertSame(5, $this->rowCount(TableRegistry::COMMENTS));
        $this->assertSame([], $this->openPayloads());
        foreach ($ids as $id) {
            $this->assertNotNull($this->imported($id));
        }
    }

    public function test_a_failed_batch_is_retried_and_the_import_resumes_without_duplicates(): void
    {
        $post = $this->wpPost();
        $top = $this->nativeComment($post);
        $ids = [$top];
        for ($i = 0; $i < 4; ++$i) {
            $ids[] = $this->nativeReply($post, $top);
        }
        $this->failOnMapInsert(3);
        $this->queue()->enqueue(NativeImportJob::TYPE, NativeImportJob::payload());

        $this->runner()->run();

        $job = $this->jobRows()->findById($this->openIds()[0]);
        $this->assertNotNull($job);
        $this->assertSame(JobStatus::PENDING, $job->status, 'Retried later with backoff.');
        $this->assertSame(1, $job->attempts);
        $this->assertStringContainsString('DatabaseError', (string) $job->lastError);
        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENTS), 'What was committed before the failure stays.');
        $this->assertSame(2, $this->rowCount(TableRegistry::COMMENT_IMPORTS));
        $this->assertSame(ImportStatus::WAITING, $this->import()->status()->state);
        $this->assertNotNull($this->import()->status()->lastError);

        $this->assertNotNull($this->failure);
        remove_filter('query', $this->failure);
        $this->failure = null;
        $this->clock->advance(3_600_000);
        $this->runner()->run();

        $this->assertSame(5, $this->rowCount(TableRegistry::COMMENTS), 'Each comment once.');
        $this->assertSame(5, $this->rowCount(TableRegistry::COMMENT_IMPORTS));
        $qTop = $this->importedOrFail($top);
        $this->assertSame(4, $qTop->repliesCount);
        $postId = (string) $this->posts()->findByEntity(EntityId::fromPostId($post))?->id;
        $this->assertSame(5, $this->counter(TableRegistry::POSTS, 'commentCount', $postId));
        $this->assertCountersMatchRecount([$postId], [$qTop->profileId], [$qTop->id]);
        $status = $this->import()->status();
        $this->assertSame(ImportStatus::IDLE, $status->state);
        $this->assertSame(0, $status->progress->remaining());
    }

    public function test_the_status_shows_the_progress_and_the_jobs_state(): void
    {
        $post = $this->wpPost();
        $this->nativeComment($post);
        $this->nativeComment($post, ['comment_content' => '<img src="https://example.org/x.png">']);
        $this->nativeComment($post);
        $this->nativeComment($post, ['comment_approved' => 'spam']);
        $this->nativeComment($post, ['comment_type' => 'pingback']);
        $import = $this->import();

        $before = $import->status();
        $this->assertSame(ImportStatus::IDLE, $before->state);
        $this->assertSame([3, 0, 0, 3], $this->numbers($before));

        $jobId = $import->start();
        $this->assertIsString($jobId);
        $this->assertNotFalse(wp_next_scheduled('quelora_comments_run_jobs', [$jobId]), 'WP-Cron runs it soon.');
        $this->assertNull($import->start(), 'One import at a time.');
        $this->assertSame(ImportStatus::WAITING, $import->status()->state);

        $this->runner()->run();

        $after = $import->status();
        $this->assertSame(ImportStatus::IDLE, $after->state);
        $this->assertNull($after->lastError);
        $this->assertSame([3, 2, 1, 0], $this->numbers($after));
    }

    public function test_running_the_whole_import_in_one_process_reports_each_batch(): void
    {
        $post = $this->wpPost();
        for ($i = 0; $i < 5; ++$i) {
            $this->nativeComment($post);
        }
        $batches = [];

        $totals = $this->import()->runAll(static function ($batch) use (&$batches): void {
            $batches[] = [$batch->imported, $batch->more];
        }, 2);

        $this->assertSame([[2, true], [2, true], [1, false]], $batches);
        $this->assertSame(5, $totals->imported);
        $this->assertSame(0, $totals->skipped);
    }

    /**
     * Makes the `$nth` insert into the import map fail as a database error would.
     */
    private function failOnMapInsert(int $nth): void
    {
        $table = $this->tables->name(TableRegistry::COMMENT_IMPORTS);
        $seen = 0;
        $this->failure = static function (string $query) use ($table, $nth, &$seen): string {
            if (!str_starts_with($query, "INSERT INTO `{$table}`")) {
                return $query;
            }

            return ++$seen === $nth ? 'INSERT INTO `quelora_missing_table` (`x`) VALUES (1)' : $query;
        };
        add_filter('query', $this->failure);
    }

    /**
     * Importable, imported, skipped and remaining comments.
     *
     * @return list<int>
     */
    private function numbers(ImportStatus $status): array
    {
        $progress = $status->progress;

        return [$progress->importable, $progress->imported, $progress->skipped, $progress->remaining()];
    }

    /**
     * Ids of the waiting or running import jobs.
     *
     * @return list<string>
     */
    private function openIds(): array
    {
        $wpdb = $this->db();

        return $wpdb->get_col($wpdb->prepare(
            'SELECT _id FROM %i WHERE type = %s AND status IN (%s, %s) ORDER BY _id',
            $this->tables->name(TableRegistry::JOBS),
            NativeImportJob::TYPE,
            JobStatus::PENDING,
            JobStatus::RUNNING
        ));
    }

    /**
     * Payloads of the waiting import jobs.
     *
     * @return list<mixed>
     */
    private function openPayloads(): array
    {
        $wpdb = $this->db();
        $payloads = $wpdb->get_col($wpdb->prepare(
            'SELECT payload FROM %i WHERE type = %s AND status = %s ORDER BY _id',
            $this->tables->name(TableRegistry::JOBS),
            NativeImportJob::TYPE,
            JobStatus::PENDING
        ));

        return array_map(static fn (string $payload): mixed => json_decode($payload, true), $payloads);
    }
}
