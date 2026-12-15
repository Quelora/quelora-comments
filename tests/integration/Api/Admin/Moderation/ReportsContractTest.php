<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Moderation;

use Quelora\Comments\Tests\Contract\Harness\Fixture;

/**
 * M1 `GET /client/reports` and M2 `PATCH /client/reports/:reportId/resolve` (specs/admin-api.md §3.2) against the
 * golden fixtures, on the recorded reports (ModerationTestCase::reportScenario()), in the order they were recorded.
 */
final class ReportsContractTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        $this->reportScenario();
    }

    public function test_the_queue_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/reports');
        $this->assertAdminRecorded('client/reports-by-date');
        // §0.3: without cid the site's reports, as the recording's fallback to the active client.
        $this->assertAdminRecorded('client/reports-without-cid');
    }

    public function test_resolving_answers_as_recorded_and_resolves_comment_reports_too(): void
    {
        $fixture = $this->adminFixture('client/reports-resolve');

        $response = $this->sendAdmin('client/reports-resolve');

        // Defect D14: the original refused every comment report; the port resolves it.
        $this->assertSame(403, $fixture->status, 'The recording refused it.');
        $this->assertSame(200, $response->status);
        $report = $response->body->data;
        $this->assertSame($this->vars['REPORT_ID'], $report->_id);
        $this->assertSame('comment', $report->target_type);
        $this->assertSame($this->vars['COMMENT_ID_2'], $report->target_id);
        $this->assertSame($this->vars['POST_ID'], $report->context_id, 'The post, as in M1.');
        $this->assertEquals(
            (object) ['_id' => $this->user2['profile']->id, 'cid' => self::CID],
            $report->reported_profile
        );
        $this->assertSame('resolved', $report->status);
        $this->assertSame('Synthetic resolution.', $report->resolution_reason);
        $this->assertCount(1, $report->reports);
        $this->assertSame('Synthetic report observation.', $report->reports[0]->reason);
        $this->assertSame('community', $report->reports[0]->source);

        $this->assertAdminRecorded('client/reports-resolve-profile');
        $this->assertAdminRecorded('client/reports-resolve-invalid-id');
        $this->assertAdminRecorded('client/reports-resolve-unknown');
        $this->assertAdminRecorded(
            'client/reports-after-resolve',
            static fn (Fixture $fixture) => self::withoutTheResolvedCommentReport($fixture)
        );
    }

    /**
     * The recording's comment report stayed pending (Defect D14); here it was resolved, so it leaves the queue. It is
     * the oldest report, the last of the page.
     */
    private static function withoutTheResolvedCommentReport(Fixture $fixture): void
    {
        $data = $fixture->responseBody->data;
        $last = array_pop($data->reports);
        self::assertSame('Contract fixture comment from the second user', $last->comment->text);
        $data->pagination->totalItems = count($data->reports);
    }
}
