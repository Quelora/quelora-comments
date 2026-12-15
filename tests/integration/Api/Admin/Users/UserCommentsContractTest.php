<?php

declare(strict_types=1);

namespace Quelora\Comments\Tests\Integration\Api\Admin\Users;

use Quelora\Comments\Infrastructure\Database\SqlDateTime;
use Quelora\Comments\Tests\Integration\Api\Admin\Moderation\ModerationTestCase;

/**
 * U2 `GET /client/users/:author/stats` and U3 `GET /client/users/:author/comments-list` (specs/admin-api.md §3.3)
 * against the golden fixtures, on the scenario they were recorded on: the first member's four comments, the one they
 * deleted included.
 */
final class UserCommentsContractTest extends ModerationTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        // As recorded: the comment its author deleted was written right after the edited one, before the replies.
        $written = SqlDateTime::fromMilliseconds($this->clock->now - 48 * 60000);
        $this->updateComment('DELETE_ID', [
            'text' => 'Contract fixture comment to delete',
            'created_at' => $written,
            'updated_at' => $written,
        ]);
    }

    public function test_the_statistics_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-stats');
    }

    public function test_the_statistics_of_a_range_without_comments_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-stats-range');
    }

    public function test_the_comments_answer_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-comments-list');
    }

    public function test_the_comments_search_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-comments-list-search');
    }

    public function test_an_unknown_profile_answers_as_recorded(): void
    {
        $this->assertAdminRecorded('client/users-comments-list-unknown');
    }

    public function test_requests_without_cid_name_the_site(): void
    {
        foreach (['client/users-stats-missing-cid', 'client/users-comments-list-missing-cid'] as $case) {
            $fixture = $this->adminFixture($case);

            $response = $this->sendAdmin($case);

            // §0.3: an absent cid names the site (the original answered 400 `CID required`).
            $this->assertSame(400, $fixture->status, $case . ': the recording refused it.');
            $this->assertSame(200, $response->status, $case);
            $this->assertTrue($response->body->success, $case);
        }
    }

    public function test_another_cid_is_refused(): void
    {
        $author = '/client/users/' . $this->vars['AUTHOR'];
        foreach (['/stats', '/comments-list'] as $route) {
            $response = $this->admin('GET', $author . $route, ['cid' => 'QU-ABCDEFGH-IJKLM']);

            $this->assertSame(403, $response->get_status(), $route);
            $this->assertSame(['success' => false, 'error' => 'Access denied'], $response->get_data(), $route);
        }
    }
}
