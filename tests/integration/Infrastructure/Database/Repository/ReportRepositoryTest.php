<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Infrastructure\Database\Repository;

use Quelora\Comments\Infrastructure\Database\DuplicateRow;
use Quelora\Comments\Infrastructure\Database\Repository\Profiles\ProfileRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportEntryRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportRecord;
use Quelora\Comments\Infrastructure\Database\Repository\Reports\ReportSubmission;

/**
 * Covers the Report aggregate: the write algorithm of §7.3, resolution, lists and the unique indexes.
 */
final class ReportRepositoryTest extends RepositoryTestCase
{
    private ProfileRecord $accused;

    private string $commentId;

    private string $postId;

    public function set_up(): void
    {
        parent::set_up();

        $post = $this->makePost();
        $this->accused = $this->makeProfile('accused');
        $this->commentId = $this->makeComment($post, $this->accused)->id;
        $this->postId = $post->id;
    }

    public function test_the_first_report_creates_the_aggregate_and_its_entry(): void
    {
        $reporter = $this->makeProfile('reporter');

        $this->assertTrue($this->reports()->submit($this->submission($reporter, 'spam', 'Looks automated')));

        $report = $this->reports()->findByTarget($this->commentId, 'comment');
        $this->assertNotNull($report);
        $this->assertSame($this->accused->id, $report->reportedProfile);
        $this->assertSame($this->postId, $report->contextId);
        $this->assertSame('pending', $report->status);
        $this->assertSame($this->now(), $report->createdAt);
        $this->assertSame($this->now(), $report->updatedAt);
        $entries = $this->reports()->entries($report->id);
        $this->assertCount(1, $entries);
        $this->assertSame(0, $entries[0]->position);
        $this->assertSame($reporter->id, $entries[0]->profileId);
        $this->assertSame('spam', $entries[0]->reportType);
        $this->assertSame('Looks automated', $entries[0]->reason);
        $this->assertSame('community', $entries[0]->source);
        $this->assertEquals($report, $this->reports()->findById($report->id));
    }

    public function test_later_reporters_append_entries_and_refresh_updated_at(): void
    {
        $first = $this->makeProfile('first');
        $second = $this->makeProfile('second');
        $this->reports()->submit($this->submission($first));
        $this->clock->advance(5000);

        $this->assertTrue($this->reports()->submit($this->submission($second)));

        $report = $this->reports()->findByTarget($this->commentId, 'comment');
        $this->assertNotNull($report);
        $this->assertSame($this->now(), $report->updatedAt);
        $this->assertNotSame($report->createdAt, $report->updatedAt);
        $this->assertSame(
            [[0, $first->id], [1, $second->id]],
            array_map(
                fn (ReportEntryRecord $e): array => [$e->position, $e->profileId],
                $this->reports()->entries($report->id)
            )
        );
        $this->assertSame(2, $this->reports()->countEntries($report->id));
    }

    public function test_a_reporter_reports_a_target_once(): void
    {
        $reporter = $this->makeProfile('reporter');
        $this->reports()->submit($this->submission($reporter));
        $this->clock->advance(5000);

        $this->assertFalse($this->reports()->submit($this->submission($reporter)));

        $report = $this->reports()->findByTarget($this->commentId, 'comment');
        $this->assertNotNull($report);
        $this->assertSame(1, $this->reports()->countEntries($report->id));
        $this->assertSame($report->createdAt, $report->updatedAt, 'Nothing was saved.');
    }

    public function test_a_resolved_report_stays_resolved_when_it_receives_a_new_entry(): void
    {
        $this->reports()->submit($this->submission($this->makeProfile('first')));
        $report = $this->reports()->findByTarget($this->commentId, 'comment');
        $this->assertNotNull($report);
        $this->clock->advance(1000);

        $resolved = $this->reports()->resolve($report->id, 'Checked');
        $this->assertNotNull($resolved);
        $this->assertSame('resolved', $resolved->status);
        $this->assertSame('Checked', $resolved->resolutionReason);
        $this->assertSame($this->now(), $resolved->updatedAt);
        $this->assertSame('Checked', $this->reports()->resolve($report->id, null)?->resolutionReason, 'Kept.');

        $this->reports()->submit($this->submission($this->makeProfile('second')));
        $this->assertSame('resolved', $this->reports()->findById($report->id)?->status);
    }

    public function test_a_resolution_reason_may_hold_any_character(): void
    {
        $this->reports()->submit($this->submission($this->makeProfile('first')));
        $report = $this->reports()->findByTarget($this->commentId, 'comment');
        $this->assertNotNull($report);
        $reason = 'Revisado: <b>spam</b> 🚫 ' . str_repeat('é', 270);

        $this->assertSame($reason, $this->reports()->resolve($report->id, $reason)?->resolutionReason);
        $this->assertNull($this->reports()->resolve('f00df00df00df00df00df00d', 'x'), 'Unknown report.');
    }

    public function test_a_profile_report_has_no_context(): void
    {
        $reporter = $this->makeProfile('reporter');
        $submission = new ReportSubmission($this->accused->id, 'profile', $this->accused->id, null, $reporter->id);

        $this->assertTrue($this->reports()->submit($submission));

        $report = $this->reports()->findByTarget($this->accused->id, 'profile');
        $this->assertNotNull($report);
        $this->assertNull($report->contextId);
        $this->assertSame('other', $this->reports()->entries($report->id)[0]->reportType);
        $this->assertNull($this->reports()->findByTarget($this->accused->id, 'comment'));
    }

    public function test_a_target_has_one_report(): void
    {
        $this->reports()->submit($this->submission($this->makeProfile('first')));
        $twin = new ReportRecord(
            $this->ids->generate(),
            $this->commentId,
            'comment',
            $this->accused->id,
            $this->now(),
            $this->now()
        );

        $this->assertDuplicate('target', fn () => $this->reports()->insert($twin));
    }

    public function test_a_reporter_has_one_entry_per_report(): void
    {
        $reporter = $this->makeProfile('reporter');
        $this->reports()->submit($this->submission($reporter));
        $reportId = (string) $this->reports()->findByTarget($this->commentId, 'comment')?->id;
        $twin = new ReportEntryRecord($this->ids->generate(), $reportId, 1, $reporter->id, 'other', $this->now());

        $this->assertDuplicate('report_reporter', fn () => $this->reports()->insertEntry($twin));
    }

    public function test_an_array_position_is_taken_once(): void
    {
        $this->reports()->submit($this->submission($this->makeProfile('first')));
        $reportId = (string) $this->reports()->findByTarget($this->commentId, 'comment')?->id;
        $other = $this->makeProfile('second');
        $twin = new ReportEntryRecord($this->ids->generate(), $reportId, 0, $other->id, 'other', $this->now());

        $this->assertDuplicate('report_position', fn () => $this->reports()->insertEntry($twin));
    }

    public function test_pages_newest_first_by_status(): void
    {
        $reporter = $this->makeProfile('reporter');
        $targets = [$this->makeProfile('one'), $this->makeProfile('two'), $this->makeProfile('three')];
        $ids = [];
        foreach ($targets as $target) {
            $this->clock->advance(1000);
            $this->reports()->submit(new ReportSubmission($target->id, 'profile', $target->id, null, $reporter->id));
            $ids[] = (string) $this->reports()->findByTarget($target->id, 'profile')?->id;
        }
        $this->reports()->resolve($ids[1], null);

        $ofIds = fn (array $reports): array => array_map(fn (ReportRecord $r): string => $r->id, $reports);
        $this->assertSame([$ids[2], $ids[1], $ids[0]], $ofIds($this->reports()->page(null, null, 10)));
        $this->assertSame([$ids[2], $ids[0]], $ofIds($this->reports()->page('pending', null, 10)));
        $this->assertSame([$ids[0]], $ofIds($this->reports()->page('pending', $ids[2], 10)));
        $this->assertSame([$ids[1]], $ofIds($this->reports()->page('resolved', null, 10)));
    }

    private function submission(
        ProfileRecord $reporter,
        string $type = 'other',
        ?string $reason = null
    ): ReportSubmission {
        return new ReportSubmission(
            $this->commentId,
            'comment',
            $this->accused->id,
            $this->postId,
            $reporter->id,
            $type,
            $reason,
            'community'
        );
    }

    /**
     * @param callable(): mixed $write
     */
    private function assertDuplicate(string $key, callable $write): void
    {
        try {
            $write();
            $this->fail("Expected a duplicate on {$key}.");
        } catch (DuplicateRow $duplicate) {
            $this->assertSame($key, $duplicate->key());
        }
    }
}
